/**
 * useInvestigationsWebSocket — what the canvas does with realtime events.
 *
 *  - node.added / node.updated carry ids + geometry only (the server stopped broadcasting
 *    notes/tags/labels, which REST masks per viewer): the hook refetches the graph over REST.
 *    So do connection.added / connection.updated (no relationship type/label, sentiment,
 *    weight or notes).
 *  - cursor whispers: the sender is Reverb's authenticated user id (the listener's metadata),
 *    never a client-supplied `data.user_id`.
 *  - own-event filter: the backend sends `user.record_id`, not `user_id`.
 *  - `.channel.access.revoked` (and a refused re-subscription): leave the canvas + refetch.
 */
import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest';
import { renderHook, waitFor, act } from '@testing-library/react';

type Handler = (data: unknown, metadata?: unknown) => void;

const mocks = vi.hoisted(() => {
  const handlers: Record<string, Handler> = {};
  const privateHandlers: Record<string, Handler> = {};
  const whispers: Record<string, Handler> = {};
  const errorHandlers: Handler[] = [];
  const whisperSpy = vi.fn();
  const leaveSpy = vi.fn();
  const channel = {
    listen: vi.fn((event: string, cb: Handler) => {
      handlers[event] = cb;
      return channel;
    }),
    listenForWhisper: vi.fn((event: string, cb: Handler) => {
      whispers[event] = cb;
      return channel;
    }),
    stopListening: vi.fn(() => channel),
    whisper: whisperSpy,
    error: vi.fn((cb: Handler) => {
      errorHandlers.push(cb);
      return channel;
    }),
  };
  const privateChannel = {
    listen: vi.fn((event: string, cb: Handler) => {
      privateHandlers[event] = cb;
      return privateChannel;
    }),
    stopListening: vi.fn(() => privateChannel),
  };
  const joinSpy = vi.fn(() => channel);
  const privateSpy = vi.fn(() => privateChannel);
  const EchoMock = vi.fn().mockImplementation(function () {
    return {
      join: joinSpy,
      private: privateSpy,
      leave: leaveSpy,
      disconnect: vi.fn(),
      connector: { pusher: { connection: { bind: vi.fn() } } },
      options: { auth: { headers: {} as Record<string, string> } },
    };
  });
  const store = {
    handleNodeAdded: vi.fn(),
    handleNodeMoved: vi.fn(),
    handleNodeUpdated: vi.fn(),
    handleNodeRemoved: vi.fn(),
    handleConnectionAdded: vi.fn(),
    handleConnectionUpdated: vi.fn(),
    handleConnectionRemoved: vi.fn(),
    handleDrawingAdded: vi.fn(),
    handleDrawingUpdated: vi.fn(),
    handleDrawingRemoved: vi.fn(),
    handleUserJoined: vi.fn(),
    handleUserLeft: vi.fn(),
    handleCursorMoved: vi.fn(),
    handleCanvasStateUpdated: vi.fn(),
    refreshGraphData: vi.fn(() => Promise.resolve()),
  };
  return { handlers, privateHandlers, whispers, errorHandlers, whisperSpy, leaveSpy, joinSpy, privateSpy, EchoMock, store };
});

vi.mock('laravel-echo', () => ({ default: mocks.EchoMock }));
vi.mock('pusher-js', () => ({ default: class PusherMock {} }));
vi.mock('@/api/client', () => ({ getPartitionId: () => 'part-1', default: {} }));
vi.mock('@/api/websocket.api', () => ({
  getWebSocketToken: vi.fn(() => Promise.resolve({ ws_token: 'tok', expires_in: 300 })),
}));
vi.mock('@/store/toastStore', () => ({
  toast: { info: vi.fn(), success: vi.fn(), error: vi.fn(), warning: vi.fn() },
}));
vi.mock('@/store/authStore', () => {
  const state = { user: { record_id: 'me', username: 'me' } };
  const useAuthStore = Object.assign(() => state, { getState: () => state });
  return { useAuthStore };
});
vi.mock('@/modules/investigations/store', () => ({
  useInvestigationsStore: () => mocks.store,
}));

import { useInvestigationsWebSocket } from '../useInvestigationsWebSocket';
import { defined } from '@/test/defined';
import { pageAt } from '@/test/pageAt';

const { handlers, privateHandlers, whispers, errorHandlers, store } = mocks;

/** The listener the hook registered for `event`, or a test failure naming it. */
const listener = (table: Record<string, Handler>, event: string): Handler =>
  defined(table[event], `the ${event} listener`);

beforeEach(() => {
  vi.useRealTimers();
  for (const k of Object.keys(handlers)) delete handlers[k];
  for (const k of Object.keys(privateHandlers)) delete privateHandlers[k];
  for (const k of Object.keys(whispers)) delete whispers[k];
  errorHandlers.length = 0;
  Object.values(store).forEach((fn) => (fn as ReturnType<typeof vi.fn>).mockClear());
  mocks.leaveSpy.mockClear();
  mocks.whisperSpy.mockClear();
});

async function mountOn(invId = 'inv-1') {
  const hook = renderHook(() => useInvestigationsWebSocket(invId));
  await waitFor(() => expect(handlers['.node.updated']).toBeTruthy());
  return hook;
}

describe('useInvestigationsWebSocket', () => {
  it('refetches the graph over REST on node.updated instead of merging the broadcast payload', async () => {
    await mountOn();

    act(() => {
      listener(handlers, '.node.updated')({
        node: { record_id: 'n1', investigation_id: 'inv-1', x: 1, y: 2 },
        user: { record_id: 'someone-else', username: 'x' },
      });
    });

    await waitFor(() => expect(store.refreshGraphData).toHaveBeenCalled());
    expect(store.handleNodeUpdated).not.toHaveBeenCalled();
  });

  it('refetches the graph on node.added from another user', async () => {
    await mountOn();

    act(() => {
      listener(handlers, '.node.added')({
        node: { record_id: 'n2', investigation_id: 'inv-1', x: 1, y: 2 },
        user: { record_id: 'someone-else', username: 'x' },
      });
    });

    await waitFor(() => expect(store.refreshGraphData).toHaveBeenCalled());
    expect(store.handleNodeAdded).not.toHaveBeenCalled();
  });

  it('refetches the graph on connection.added / connection.updated (ids + geometry only)', async () => {
    await mountOn();

    for (const event of ['.connection.added', '.connection.updated']) {
      store.refreshGraphData.mockClear();
      act(() => {
        listener(handlers, event)({
          connection: { record_id: 'c1', investigation_id: 'inv-1', from_node_id: 'n1', to_node_id: 'n2' },
          user: { record_id: 'someone-else', username: 'x' },
        });
      });
      await waitFor(() => expect(store.refreshGraphData).toHaveBeenCalled());
    }
    expect(store.handleConnectionAdded).not.toHaveBeenCalled();
    expect(store.handleConnectionUpdated).not.toHaveBeenCalled();
  });

  it('ignores its own events, identified by user.record_id', async () => {
    await mountOn();

    act(() => {
      listener(handlers, '.node.moved')({ node_id: 'n1', x: 5, y: 6, z_index: 1, user: { record_id: 'me', username: 'me' } });
    });
    expect(store.handleNodeMoved).not.toHaveBeenCalled();

    act(() => {
      listener(handlers, '.node.moved')({ node_id: 'n1', x: 5, y: 6, z_index: 1, user: { record_id: 'other', username: 'o' } });
    });
    expect(store.handleNodeMoved).toHaveBeenCalledWith('n1', 5, 6, 1, 'other');
  });

  it("attributes a cursor whisper to Reverb's authenticated user id, not data.user_id", async () => {
    await mountOn();

    act(() => {
      listener(whispers, 'cursor')({ user_id: 'spoofed-victim', x: 10, y: 20 }, { user_id: 'real-sender' });
    });
    expect(store.handleCursorMoved).toHaveBeenCalledWith('real-sender', { x: 10, y: 20 });
    expect(store.handleCursorMoved).not.toHaveBeenCalledWith('spoofed-victim', expect.anything());

    store.handleCursorMoved.mockClear();
    act(() => {
      listener(whispers, 'cursor')({ user_id: 'spoofed-victim', x: 1, y: 1 }, {});
    });
    expect(store.handleCursorMoved).not.toHaveBeenCalled();
  });

  it('whispers only the cursor position', async () => {
    const { result } = await mountOn();

    act(() => {
      result.current.broadcastCursor(3, 4);
    });

    expect(mocks.whisperSpy).toHaveBeenCalledWith('cursor', { x: 3, y: 4 });
  });

  it('leaves the canvas and refetches when its access is revoked', async () => {
    await mountOn();
    await waitFor(() => expect(privateHandlers['.channel.access.revoked']).toBeTruthy());

    act(() => {
      listener(privateHandlers, '.channel.access.revoked')({
        channel_name: 'investigation.canvas.inv-1',
        channel_type: 'investigation.canvas',
        resource_id: 'inv-1',
        reason: 'share_revoked',
      });
    });

    expect(mocks.leaveSpy).toHaveBeenCalledWith('investigation.canvas.inv-1');
    await waitFor(() => expect(store.refreshGraphData).toHaveBeenCalled());
  });

  it('handles a failed channel join instead of leaving an unhandled rejection', async () => {
    // subscribe() runs from an effect (and the reconnect timer) without anyone awaiting it
    const unhandled = vi.fn();
    process.on('unhandledRejection', unhandled);
    const consoleError = vi.spyOn(console, 'error').mockImplementation(() => {});
    mocks.joinSpy.mockImplementationOnce(() => {
      throw new Error('join failed');
    });
    try {
      renderHook(() => useInvestigationsWebSocket('inv-broken'));
      await waitFor(() => expect(mocks.joinSpy).toHaveBeenCalledWith('investigation.canvas.inv-broken'));
      // give a rejected promise time to reach the unhandled-rejection tracker
      await new Promise((resolve) => setTimeout(resolve, 20));
      expect(unhandled).not.toHaveBeenCalled();
    } finally {
      process.off('unhandledRejection', unhandled);
      consoleError.mockRestore();
    }
  });
});

// One SPA build serves the local gateway over http (:8088) and https (:8443): with VITE_REVERB_*
// blank the socket goes to the page's own origin (frontend/src/services/reverbEndpoint.ts), which
// the CSP's connect-src 'self' allows. Before, it went to port 8080 (443 with TLS), without TLS
// unless VITE_REVERB_SCHEME said https.
describe('useInvestigationsWebSocket: where it dials Reverb', () => {
  let restorePage: (() => void) | null = null;
  afterEach(() => {
    restorePage?.();
    restorePage = null;
    vi.unstubAllEnvs();
  });

  it.each([
    ['https://localhost:8443/apps/investigations', { wsHost: 'localhost', wsPort: 8443, wssPort: 8443, forceTLS: true }],
    ['http://127.0.0.1:8088/apps/investigations', { wsHost: '127.0.0.1', wsPort: 8088, wssPort: 8088, forceTLS: false }],
  ])('follows the page at %s when VITE_REVERB_* are blank', async (url, want) => {
    vi.stubEnv('VITE_REVERB_HOST', '');
    vi.stubEnv('VITE_REVERB_PORT', '');
    vi.stubEnv('VITE_REVERB_SCHEME', '');
    vi.stubEnv('VITE_REVERB_APP_KEY', 'test-app-key'); // keeps frontend/.env's value out of failure output
    restorePage = pageAt(url);
    mocks.EchoMock.mockClear();

    await mountOn();

    expect(mocks.EchoMock).toHaveBeenCalledTimes(1);
    expect(mocks.EchoMock).toHaveBeenCalledWith(expect.objectContaining(want));
  });
});
