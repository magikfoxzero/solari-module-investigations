import { useEffect, useRef, useCallback, useMemo, useState } from 'react';
import Echo from 'laravel-echo';
import Pusher from 'pusher-js';
import { useInvestigationsStore } from '@/modules/investigations/store';
import { getPartitionId } from '@/api/client';
import { getWebSocketToken } from '@/api/websocket.api';
import { keepWebSocketTokenFresh } from '@/services/wsTokenSync';
import { useAuthStore } from '@/store/authStore';
import { toast } from '@/store/toastStore';
import type {
  InvestigationNode,
  InvestigationConnection,
  InvestigationDrawing,
  CanvasState,
} from '@/modules/investigations/types';

// Connection state type
type ConnectionState = 'connecting' | 'connected' | 'disconnected' | 'reconnecting';

// Declare Pusher on window for Laravel Echo
declare global {
  interface Window {
    Pusher: typeof Pusher;
    Echo: Echo<'reverb'>;
  }
}

// Initialize Pusher globally
if (typeof window !== 'undefined') {
  window.Pusher = Pusher;
}

// Backend events name their author as `user: { record_id, username }` (UserJoinedCanvas,
// NodeAdded, ...); older payloads used a flat `user_id`.
type Authored = { user?: { record_id?: string; username?: string } | null; user_id?: string };
const authorOf = (event: Authored | null | undefined): string | undefined =>
  event?.user?.record_id ?? event?.user_id;

// Events every canvas listener is bound to (unbound on leave).
const CANVAS_EVENTS = [
  '.node.added',
  '.node.moved',
  '.node.updated',
  '.node.removed',
  '.connection.added',
  '.connection.updated',
  '.connection.removed',
  '.drawing.added',
  '.drawing.updated',
  '.drawing.removed',
  '.user.joined',
  '.user.left',
  '.canvas.state.updated',
] as const;

// node.added / node.updated carry ids + geometry only (REST masks notes, tags and labels per
// viewer, a broadcast can't): bursts of them are coalesced into one graph refetch.
const GRAPH_REFRESH_DEBOUNCE_MS = 250;

// Throttle helper for cursor updates
function throttle<T extends (...args: never[]) => unknown>(
  func: T,
  limit: number
): (...args: Parameters<T>) => void {
  let lastFunc: ReturnType<typeof setTimeout>;
  let lastRan: number;
  return function (this: unknown, ...args: Parameters<T>) {
    if (!lastRan) {
      func.apply(this, args);
      lastRan = Date.now();
    } else {
      clearTimeout(lastFunc);
      lastFunc = setTimeout(() => {
        if (Date.now() - lastRan >= limit) {
          func.apply(this, args);
          lastRan = Date.now();
        }
      }, limit - (Date.now() - lastRan));
    }
  };
}

export const useInvestigationsWebSocket = (investigationId: string | null) => {
  const echoRef = useRef<Echo<'reverb'> | null>(null);
  const currentChannelRef = useRef<string | null>(null);
  const isSubscribingRef = useRef(false);
  const wasConnectedRef = useRef(false);
  const reconnectTimeoutRef = useRef<ReturnType<typeof setTimeout> | null>(null);

  // FE-CRIT-002: Track initialization and token refresh
  const isInitializingRef = useRef(false);
  const wsTokenRef = useRef<string | null>(null);
  // Ref for subscribe so reconnection handler can call it without closure issues
  const subscribeRef = useRef<(invId: string) => Promise<void>>(async () => {});
  const tokenRefreshIntervalRef = useRef<ReturnType<typeof setInterval> | null>(null);
  // Fresh WS token right after a JWT refresh / re-issue, one retry on a 401/403 channel auth
  const stopWsTokenSyncRef = useRef<(() => void) | null>(null);

  // Determine if we're in production (enforce WSS)
  const isProduction = import.meta.env.MODE === 'production' ||
    import.meta.env.VITE_REVERB_SCHEME === 'https';

  // Track connection state
  const [connectionState, setConnectionState] = useState<ConnectionState>('disconnected');

  const { user } = useAuthStore();

  const {
    handleNodeAdded,
    handleNodeMoved,
    handleNodeUpdated,
    handleNodeRemoved,
    handleConnectionAdded,
    handleConnectionUpdated,
    handleConnectionRemoved,
    handleDrawingAdded,
    handleDrawingUpdated,
    handleDrawingRemoved,
    handleUserJoined,
    handleUserLeft,
    handleCursorMoved,
    handleCanvasStateUpdated,
    refreshGraphData,
  } = useInvestigationsStore();

  // Use refs for stable references
  const handlersRef = useRef({
    handleNodeAdded,
    handleNodeMoved,
    handleNodeUpdated,
    handleNodeRemoved,
    handleConnectionAdded,
    handleConnectionUpdated,
    handleConnectionRemoved,
    handleDrawingAdded,
    handleDrawingUpdated,
    handleDrawingRemoved,
    handleUserJoined,
    handleUserLeft,
    handleCursorMoved,
    handleCanvasStateUpdated,
    refreshGraphData,
  });
  handlersRef.current = {
    handleNodeAdded,
    handleNodeMoved,
    handleNodeUpdated,
    handleNodeRemoved,
    handleConnectionAdded,
    handleConnectionUpdated,
    handleConnectionRemoved,
    handleDrawingAdded,
    handleDrawingUpdated,
    handleDrawingRemoved,
    handleUserJoined,
    handleUserLeft,
    handleCursorMoved,
    handleCanvasStateUpdated,
    refreshGraphData,
  };

  // Track channel reference for proper cleanup
  const channelRef = useRef<ReturnType<Echo<'reverb'>['join']> | null>(null);
  // The user's private channel, for `.channel.access.revoked`
  const privateChannelNameRef = useRef<string | null>(null);
  const graphRefreshTimerRef = useRef<ReturnType<typeof setTimeout> | null>(null);

  const stopCanvasListeners = useCallback(() => {
    if (channelRef.current) {
      for (const event of CANVAS_EVENTS) {
        channelRef.current.stopListening(event);
      }
      channelRef.current = null;
    }
  }, []);

  // Refetch the graph over REST (masked for this viewer), coalescing bursts of node events
  const scheduleGraphRefresh = useCallback(() => {
    if (graphRefreshTimerRef.current) {
      clearTimeout(graphRefreshTimerRef.current);
    }
    graphRefreshTimerRef.current = setTimeout(() => {
      graphRefreshTimerRef.current = null;
      handlersRef.current.refreshGraphData().catch(() => {
        // refreshGraphData logs; the next event or a reconnect retries
      });
    }, GRAPH_REFRESH_DEBOUNCE_MS);
  }, []);

  // This user lost access to the canvas (share revoked, investigation made private, moved
  // partition...): the server has already ended the subscription; leave it and refetch, which
  // shows what they may still see (or the access error).
  const handleAccessRevoked = useCallback((invId: string) => {
    if (!invId || currentChannelRef.current !== invId) return;

    stopCanvasListeners();
    echoRef.current?.leave(`investigation.canvas.${invId}`);
    currentChannelRef.current = null;

    toast.warning('Your access to this investigation changed');
    handlersRef.current.refreshGraphData().catch(() => {
      toast.error('You no longer have access to this investigation');
    });
  }, [stopCanvasListeners]);

  // Handle reconnection - refresh WS token and state from server
  const handleReconnection = useCallback(() => {
    const invId = currentChannelRef.current;
    if (!invId || !wasConnectedRef.current) return;

    // Clear any existing reconnect timeout
    if (reconnectTimeoutRef.current) {
      clearTimeout(reconnectTimeoutRef.current);
    }

    // Every await below is inside a try/catch (and subscribe catches its own errors): the
    // promise never rejects
    const resync = async () => {
      try {
        // Refresh WS token so channel re-auth succeeds (critical on native where no cookie fallback)
        const { ws_token: freshToken } = await getWebSocketToken();
        wsTokenRef.current = freshToken;
        if (echoRef.current?.options?.auth?.headers) {
          echoRef.current.options.auth.headers['X-WS-Token'] = freshToken;
        }

        // Re-subscribe channel with fresh token (Pusher's auto re-auth already failed with stale token)
        if (invId && echoRef.current) {
          stopCanvasListeners();
          echoRef.current.leave(`investigation.canvas.${invId}`);
          currentChannelRef.current = null;
          isSubscribingRef.current = false;
          void subscribeRef.current(invId); // catches its own errors
        }
      } catch {
        // Token refresh failed - channel re-auth may still work via JWT cookie on web
      }

      toast.info('Reconnected. Syncing changes...');

      try {
        // Refresh full graph state from server to reconcile any missed updates
        await handlersRef.current.refreshGraphData();
        toast.success('Canvas synced successfully');
      } catch {
        toast.error('Failed to sync canvas. Please refresh the page.');
      }
    };

    // Debounce reconnection handling to avoid multiple rapid refreshes
    reconnectTimeoutRef.current = setTimeout(() => void resync(), 500);
  }, [stopCanvasListeners]);

  // Initialize Echo connection with short-lived WS token
  const initializeEcho = useCallback(async () => {
    if (echoRef.current || isInitializingRef.current) return;
    isInitializingRef.current = true;

    const partitionId = getPartitionId();

    try {
      setConnectionState('connecting');

      // FE-CRIT-002: Get short-lived WebSocket token instead of using JWT
      const { ws_token } = await getWebSocketToken();
      wsTokenRef.current = ws_token;

      echoRef.current = new Echo({
        broadcaster: 'reverb',
        key: import.meta.env.VITE_REVERB_APP_KEY || 'app-key',
        wsHost: import.meta.env.VITE_REVERB_HOST || window.location.hostname,
        wsPort: import.meta.env.VITE_REVERB_PORT || 8080,
        wssPort: import.meta.env.VITE_REVERB_PORT || 443,
        forceTLS: isProduction,
        // Use 'ws' transport - forceTLS ensures it uses WSS on wssPort
        enabledTransports: ['ws', 'wss'],
        authEndpoint: `${import.meta.env.VITE_API_BASE_URL || '/api'}/broadcasting/auth`,
        auth: {
          headers: {
            // FE-CRIT-002: Use short-lived WS token instead of JWT
            'X-WS-Token': ws_token,
            'X-Partition-ID': partitionId || '',
          },
        },
      });
      stopWsTokenSyncRef.current?.();
      stopWsTokenSyncRef.current = keepWebSocketTokenFresh(echoRef.current, (token) => {
        wsTokenRef.current = token;
      });

      // FE-CRIT-002: Set up token refresh for long-running connections (all in a try/catch:
      // the promise never rejects)
      const refreshWsToken = async () => {
        try {
          const { ws_token: newToken } = await getWebSocketToken();
          wsTokenRef.current = newToken;
          if (echoRef.current?.options?.auth?.headers) {
            echoRef.current.options.auth.headers['X-WS-Token'] = newToken;
          }
        } catch {
          // Token refresh failed - will get a new token on next subscription
        }
      };
      tokenRefreshIntervalRef.current = setInterval(() => void refreshWsToken(), 3 * 60 * 1000);

      // Monitor connection state changes via Pusher
      const pusher = echoRef.current.connector?.pusher;
      if (pusher) {
        pusher.connection.bind('state_change', (states: { previous: string; current: string }) => {
          const { previous, current } = states;

          // Update connection state
          if (current === 'connected') {
            setConnectionState('connected');

            // If we were previously connected and are now reconnecting, trigger reconciliation
            if (wasConnectedRef.current && (previous === 'unavailable' || previous === 'connecting')) {
              handleReconnection();
            }

            wasConnectedRef.current = true;
          } else if (current === 'connecting') {
            setConnectionState(wasConnectedRef.current ? 'reconnecting' : 'connecting');
          } else if (current === 'unavailable' || current === 'failed') {
            setConnectionState('disconnected');
          }
        });

        // Handle connection errors
        pusher.connection.bind('error', () => {
          setConnectionState('disconnected');
        });
      }

      window.Echo = echoRef.current;
    } catch {
      console.error('Failed to initialize Echo');
      setConnectionState('disconnected');
    } finally {
      isInitializingRef.current = false;
    }
  }, [handleReconnection, isProduction]);

  // Subscribe to investigation canvas channel
  const subscribe = useCallback(
    async (invId: string) => {
      // Atomic check-and-set to prevent race condition
      if (isSubscribingRef.current) {
        return;
      }
      // Set flag immediately to prevent concurrent subscriptions
      isSubscribingRef.current = true;

      // Already subscribed to this channel
      if (currentChannelRef.current === invId) {
        isSubscribingRef.current = false;
        return;
      }

      try {
        // Initialize Echo if needed (now async)
        if (!echoRef.current) {
          await initializeEcho();
        }

        const echo = echoRef.current;
        if (!echo) {
          isSubscribingRef.current = false;
          return;
        }

      // Unsubscribe from previous channel and clean up listeners
      if (currentChannelRef.current && currentChannelRef.current !== invId) {
        stopCanvasListeners();
        echo.leave(`investigation.canvas.${currentChannelRef.current}`);
        currentChannelRef.current = null;
      }

      currentChannelRef.current = invId;
      const currentUserId = user?.record_id;
      // Other users' events only (the backend sends the author as user.record_id)
      const fromOthers = (event: Authored) => {
        const author = authorOf(event);
        return author !== undefined && author !== currentUserId;
      };

      // Join the investigation canvas presence channel
      const channel = echo.join(`investigation.canvas.${invId}`);
      channelRef.current = channel;

      // Node events. node.added / node.updated carry ids + geometry only: refetch the graph
      // over REST, which masks notes/tags/labels of entities this viewer can't access.
      channel.listen('.node.added', (event: { node: Pick<InvestigationNode, 'record_id'> } & Authored) => {
        if (fromOthers(event)) {
          scheduleGraphRefresh();
        }
      });

      channel.listen('.node.moved', (event: { node_id: string; x: number; y: number; z_index: number | null } & Authored) => {
        if (fromOthers(event)) {
          handlersRef.current.handleNodeMoved(event.node_id, event.x, event.y, event.z_index, authorOf(event) as string);
        }
      });

      channel.listen('.node.updated', (event: { node: Pick<InvestigationNode, 'record_id'> } & Authored) => {
        if (fromOthers(event)) {
          scheduleGraphRefresh();
        }
      });

      channel.listen('.node.removed', (event: { node_id: string } & Authored) => {
        if (fromOthers(event)) {
          handlersRef.current.handleNodeRemoved(event.node_id, authorOf(event) as string);
        }
      });

      // Connection events. connection.added / connection.updated carry ids + geometry only (no
      // relationship type/label, sentiment, weight or notes, which REST masks per viewer):
      // refetch the graph, as for node events.
      channel.listen('.connection.added', (event: { connection: Pick<InvestigationConnection, 'record_id'> } & Authored) => {
        if (fromOthers(event)) {
          scheduleGraphRefresh();
        }
      });

      channel.listen('.connection.updated', (event: { connection: Pick<InvestigationConnection, 'record_id'> } & Authored) => {
        if (fromOthers(event)) {
          scheduleGraphRefresh();
        }
      });

      channel.listen('.connection.removed', (event: { connection_id: string } & Authored) => {
        if (fromOthers(event)) {
          handlersRef.current.handleConnectionRemoved(event.connection_id, authorOf(event) as string);
        }
      });

      // Drawing events
      channel.listen('.drawing.added', (event: { drawing: InvestigationDrawing } & Authored) => {
        if (fromOthers(event)) {
          handlersRef.current.handleDrawingAdded(event.drawing, authorOf(event) as string);
        }
      });

      channel.listen('.drawing.updated', (event: { drawing: InvestigationDrawing } & Authored) => {
        if (fromOthers(event)) {
          handlersRef.current.handleDrawingUpdated(event.drawing, authorOf(event) as string);
        }
      });

      channel.listen('.drawing.removed', (event: { drawing_id: string } & Authored) => {
        if (fromOthers(event)) {
          handlersRef.current.handleDrawingRemoved(event.drawing_id, authorOf(event) as string);
        }
      });

      // Presence events
      channel.listen('.user.joined', (event: Authored) => {
        if (fromOthers(event)) {
          handlersRef.current.handleUserJoined({
            userId: authorOf(event) as string,
            username: event.user?.username ?? '',
          });
        }
      });

      channel.listen('.user.left', (event: Authored) => {
        const author = authorOf(event);
        if (author) {
          handlersRef.current.handleUserLeft(author);
        }
      });

      // Canvas state sync
      channel.listen('.canvas.state.updated', (event: { canvas_state: CanvasState } & Authored) => {
        if (fromOthers(event)) {
          handlersRef.current.handleCanvasStateUpdated(event.canvas_state, authorOf(event) as string);
        }
      });

      // Whisper for cursor position (lightweight, not persisted). The sender is the user id
      // Reverb attaches to client events from its own presence data (pusher-js hands it over as
      // metadata.user_id) — the payload is client-controlled and is never trusted for identity.
      channel.listenForWhisper('cursor', (data: { x: number; y: number }, metadata?: { user_id?: string }) => {
        const senderId = metadata?.user_id;
        if (!senderId || senderId === currentUserId) return;
        handlersRef.current.handleCursorMoved(senderId, { x: data.x, y: data.y });
      });

      // A refused re-authorisation (403: the server ended the subscription because access was
      // lost, and the reconnect's auth was denied) means the same as the advisory below.
      channel.error((error: { status?: number } | undefined) => {
        if (error?.status === 403) {
          handleAccessRevoked(invId);
        }
      });

      // Advisory revocation notice on the user's private channel (ChannelAccessRevoked)
      const privateName = currentUserId ? `chat.private.${currentUserId}` : null;
      if (privateName && privateChannelNameRef.current !== privateName) {
        if (privateChannelNameRef.current) {
          echo.leave(privateChannelNameRef.current);
        }
        privateChannelNameRef.current = privateName;
        echo
          .private(privateName)
          .listen('.channel.access.revoked', (event: { channel_type?: string; resource_id?: string }) => {
            if (event?.channel_type === 'investigation.canvas' && event.resource_id) {
              handleAccessRevoked(event.resource_id);
            }
          });
      }
      } catch {
        // Nobody awaits subscribe (the effect below, the reconnect timer). A failed join/listen
        // leaves the canvas without realtime updates (its REST data is unaffected);
        // currentChannelRef keeps invId, so a reconnect subscribes again.
        console.error('Failed to subscribe to the investigation canvas');
      } finally {
        isSubscribingRef.current = false;
      }
    },
    [initializeEcho, user?.record_id, stopCanvasListeners, scheduleGraphRefresh, handleAccessRevoked]
  );

  // Keep ref current so reconnection handler can call it
  subscribeRef.current = subscribe;

  // Broadcast cursor position (throttled; one throttled function per user, like the
  // useCallback(throttle(...)) it replaces, without building a discarded one every render)
  const broadcastCursor = useMemo(
    () => throttle((x: number, y: number) => {
      const echo = echoRef.current;
      const channelId = currentChannelRef.current;
      if (!echo || !channelId || !user?.record_id) return;

      try {
        const channel = channelRef.current ?? echo.join(`investigation.canvas.${channelId}`);
        // Position only: receivers take the sender from Reverb's authenticated user id.
        channel.whisper('cursor', { x, y });
      } catch {
        // Ignore whisper errors
      }
    }, 50),
    [user?.record_id]
  );

  // Disconnect
  const disconnect = useCallback(() => {
    isSubscribingRef.current = false;
    isInitializingRef.current = false;

    // FE-CRIT-002: Clear token refresh interval
    if (tokenRefreshIntervalRef.current) {
      clearInterval(tokenRefreshIntervalRef.current);
      tokenRefreshIntervalRef.current = null;
    }
    wsTokenRef.current = null;
    stopWsTokenSyncRef.current?.();
    stopWsTokenSyncRef.current = null;
    if (graphRefreshTimerRef.current) {
      clearTimeout(graphRefreshTimerRef.current);
      graphRefreshTimerRef.current = null;
    }

    if (echoRef.current) {
      stopCanvasListeners();
      if (currentChannelRef.current) {
        echoRef.current.leave(`investigation.canvas.${currentChannelRef.current}`);
        currentChannelRef.current = null;
      }
      if (privateChannelNameRef.current) {
        echoRef.current.leave(privateChannelNameRef.current);
        privateChannelNameRef.current = null;
      }
      echoRef.current.disconnect();
      echoRef.current = null;
    }
  }, [stopCanvasListeners]);

  // Subscribe when investigation ID changes
  useEffect(() => {
    if (investigationId) {
      void subscribe(investigationId); // catches its own errors
    } else if (currentChannelRef.current) {
      if (echoRef.current) {
        echoRef.current.leave(`investigation.canvas.${currentChannelRef.current}`);
        currentChannelRef.current = null;
      }
    }
  }, [investigationId, subscribe]);

  // Cleanup on unmount
  useEffect(() => {
    return () => {
      // Clear any pending reconnect timeout
      if (reconnectTimeoutRef.current) {
        clearTimeout(reconnectTimeoutRef.current);
        reconnectTimeoutRef.current = null;
      }

      // FE-CRIT-002: Clear token refresh interval
      if (tokenRefreshIntervalRef.current) {
        clearInterval(tokenRefreshIntervalRef.current);
        tokenRefreshIntervalRef.current = null;
      }

      if (graphRefreshTimerRef.current) {
        clearTimeout(graphRefreshTimerRef.current);
        graphRefreshTimerRef.current = null;
      }

      stopWsTokenSyncRef.current?.();
      stopWsTokenSyncRef.current = null;

      // Stop listening to all events before cleanup
      stopCanvasListeners();
      if (echoRef.current) {
        if (currentChannelRef.current) {
          echoRef.current.leave(`investigation.canvas.${currentChannelRef.current}`);
        }
        if (privateChannelNameRef.current) {
          echoRef.current.leave(privateChannelNameRef.current);
          privateChannelNameRef.current = null;
        }
        echoRef.current.disconnect();
        echoRef.current = null;
      }

      // Reset connection state
      wasConnectedRef.current = false;
    };
    // stopCanvasListeners is a useCallback with no deps: stable, so this still runs only on unmount
  }, [stopCanvasListeners]);

  return {
    subscribe,
    disconnect,
    broadcastCursor,
    isConnected: !!echoRef.current,
    connectionState,
  };
};

export default useInvestigationsWebSocket;
