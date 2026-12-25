import { describe, it, expect, beforeEach, vi } from 'vitest';
import { useInvestigationsStore } from '../store';
import type { InvestigationNode } from '../types';
import {
  makeConnection,
  makeDrawing,
  makeGraph,
  makeInvestigation,
  makeInvestigationStatistics,
  makeNode,
  makeTimeline,
} from './fixtures';

// Mock the investigations API
vi.mock('@/modules/investigations/api', () => ({
  listInvestigations: vi.fn(),
  createInvestigation: vi.fn(),
  getInvestigation: vi.fn(),
  updateInvestigation: vi.fn(),
  deleteInvestigation: vi.fn(),
  searchInvestigations: vi.fn(),
  getInvestigationStats: vi.fn(),
  updateCanvasState: vi.fn(),
  addNode: vi.fn(),
  updateNode: vi.fn(),
  deleteNode: vi.fn(),
  bulkAddNodes: vi.fn(),
  updateNodePositions: vi.fn(),
  createConnection: vi.fn(),
  updateConnection: vi.fn(),
  deleteConnection: vi.fn(),
  addDrawing: vi.fn(),
  updateDrawing: vi.fn(),
  deleteDrawing: vi.fn(),
  batchUpdateDrawings: vi.fn(),
  getTimeline: vi.fn(),
  getGraph: vi.fn(),
  applyLayout: vi.fn(),
}));

import * as investigationsApi from '@/modules/investigations/api';

describe('investigationsStore', () => {
  beforeEach(() => {
    // Reset store state before each test
    useInvestigationsStore.setState({
      investigations: [],
      listLoading: false,
      pagination: { total: 0, per_page: 20, current_page: 1, last_page: 1 },
      statistics: null,
      currentInvestigation: null,
      nodes: [],
      connections: [],
      drawings: [],
      graphLoading: false,
      selectedNodeIds: new Set(),
      selectedConnectionId: null,
      selectedDrawingIds: new Set(),
      viewport: { x: 0, y: 0 },
      zoom: 1,
      isPanning: false,
      currentTool: 'select',
      drawingTool: 'pencil',
      drawColor: '#ef4444',
      drawSize: 4,
      connectFrom: null,
      connectionStyle: 'solid',
      connectionColor: '#6366f1',
      connectionThickness: 2,
      connectionArrowType: 'forward',
      connectionPathType: 'curved',
      onlineUsers: [],
      cursors: new Map(),
      timelineData: null,
      timelineLoading: false,
      error: null,
      isSaving: false,
    });
    vi.clearAllMocks();
  });

  // ============================================
  // List View Tests
  // ============================================

  describe('loadInvestigations', () => {
    it('should load investigations successfully', async () => {
      const mockInvestigations = [makeInvestigation()];
      const mockPagination = { total: 1, per_page: 20, current_page: 1, last_page: 1, from: 1, to: 1 };

      vi.mocked(investigationsApi.listInvestigations).mockResolvedValue({
        investigations: mockInvestigations,
        pagination: mockPagination,
      });

      const { loadInvestigations } = useInvestigationsStore.getState();
      await loadInvestigations();

      const state = useInvestigationsStore.getState();
      expect(state.investigations).toEqual(mockInvestigations);
      expect(state.pagination).toEqual(mockPagination);
      expect(state.listLoading).toBe(false);
      expect(state.error).toBeNull();
    });

    it('should handle load error', async () => {
      vi.mocked(investigationsApi.listInvestigations).mockRejectedValue(new Error('Network error'));

      const { loadInvestigations } = useInvestigationsStore.getState();
      await loadInvestigations();

      const state = useInvestigationsStore.getState();
      expect(state.investigations).toEqual([]);
      expect(state.listLoading).toBe(false);
      expect(state.error).toBe('Network error');
    });
  });

  describe('createInvestigation', () => {
    it('should create investigation and add to list', async () => {
      const newInvestigation = makeInvestigation({ record_id: 'inv-new' });
      vi.mocked(investigationsApi.createInvestigation).mockResolvedValue(newInvestigation);

      const { createInvestigation } = useInvestigationsStore.getState();
      const result = await createInvestigation({
        title: 'New Investigation',
        description: 'Test',
        status: 'open',
        priority: 'medium',
      });

      const state = useInvestigationsStore.getState();
      expect(result).toEqual(newInvestigation);
      expect(state.investigations).toContainEqual(newInvestigation);
    });

    it('should return null on error', async () => {
      vi.mocked(investigationsApi.createInvestigation).mockRejectedValue(new Error('Failed'));

      const { createInvestigation } = useInvestigationsStore.getState();
      const result = await createInvestigation({
        title: 'New Investigation',
        status: 'open',
        priority: 'medium',
      });

      expect(result).toBeNull();
      expect(useInvestigationsStore.getState().error).toBe('Failed');
    });
  });

  describe('deleteInvestigation', () => {
    it('should remove investigation from list', async () => {
      const investigation = makeInvestigation();
      useInvestigationsStore.setState({ investigations: [investigation] });

      const records = { records_deleted: 2, records_kept: 1 };
      vi.mocked(investigationsApi.deleteInvestigation).mockResolvedValue(records);

      const { deleteInvestigation } = useInvestigationsStore.getState();
      const result = await deleteInvestigation('inv-1', true);

      expect(result).toEqual(records);
      expect(investigationsApi.deleteInvestigation).toHaveBeenCalledWith('inv-1', true);
      expect(useInvestigationsStore.getState().investigations).toEqual([]);
    });
  });

  // ============================================
  // Canvas View Tests
  // ============================================

  describe('loadInvestigation', () => {
    it('should load investigation with nodes and connections', async () => {
      const mockNodes = [makeNode()];
      const mockConnections = [makeConnection()];
      const mockDrawings = [makeDrawing()];
      const investigation = makeInvestigation({
        nodes: mockNodes,
        connections: mockConnections,
        drawings: mockDrawings,
      });

      vi.mocked(investigationsApi.getInvestigation).mockResolvedValue(investigation);

      const { loadInvestigation } = useInvestigationsStore.getState();
      await loadInvestigation('inv-1');

      const state = useInvestigationsStore.getState();
      expect(state.currentInvestigation).toEqual(investigation);
      expect(state.nodes).toEqual(mockNodes);
      expect(state.connections).toEqual(mockConnections);
      expect(state.drawings).toEqual(mockDrawings);
      expect(state.graphLoading).toBe(false);
    });
  });

  describe('clearCurrentInvestigation', () => {
    it('should clear all canvas state', () => {
      useInvestigationsStore.setState({
        currentInvestigation: makeInvestigation(),
        nodes: [makeNode()],
        connections: [makeConnection()],
        drawings: [makeDrawing()],
        selectedNodeIds: new Set(['node-1']),
      });

      const { clearCurrentInvestigation } = useInvestigationsStore.getState();
      clearCurrentInvestigation();

      const state = useInvestigationsStore.getState();
      expect(state.currentInvestigation).toBeNull();
      expect(state.nodes).toEqual([]);
      expect(state.connections).toEqual([]);
      expect(state.drawings).toEqual([]);
      expect(state.selectedNodeIds.size).toBe(0);
    });
  });

  // ============================================
  // Canvas State Tests
  // ============================================

  describe('setViewport', () => {
    it('should update viewport', () => {
      const { setViewport } = useInvestigationsStore.getState();
      setViewport({ x: 100, y: 200 });

      expect(useInvestigationsStore.getState().viewport).toEqual({ x: 100, y: 200 });
    });
  });

  describe('setZoom', () => {
    it('should update zoom within bounds', () => {
      const { setZoom } = useInvestigationsStore.getState();

      setZoom(2);
      expect(useInvestigationsStore.getState().zoom).toBe(2);

      setZoom(0.05); // Below min
      expect(useInvestigationsStore.getState().zoom).toBe(0.1);

      setZoom(5); // Above max
      expect(useInvestigationsStore.getState().zoom).toBe(4);
    });
  });

  describe('fitToContent', () => {
    it('should adjust viewport to fit content', () => {
      useInvestigationsStore.setState({
        nodes: [
          makeNode({ x: 100, y: 100, width: 200, height: 80 }),
          makeNode({ x: 400, y: 300, width: 200, height: 80, record_id: 'node-2' }),
        ],
      });

      const { fitToContent } = useInvestigationsStore.getState();
      fitToContent();

      const state = useInvestigationsStore.getState();
      expect(state.zoom).toBeLessThanOrEqual(1);
      expect(state.viewport).toBeDefined();
    });

    it('should do nothing with no content', () => {
      const initialState = useInvestigationsStore.getState();
      const { fitToContent } = useInvestigationsStore.getState();
      fitToContent();

      expect(useInvestigationsStore.getState().viewport).toEqual(initialState.viewport);
    });
  });

  // ============================================
  // Tool State Tests
  // ============================================

  describe('setTool', () => {
    it('should change current tool and cancel connection', () => {
      useInvestigationsStore.setState({ connectFrom: { nodeId: 'node-1', anchor: 'right' } });

      const { setTool } = useInvestigationsStore.getState();
      setTool('draw');

      const state = useInvestigationsStore.getState();
      expect(state.currentTool).toBe('draw');
      expect(state.connectFrom).toBeNull();
    });
  });

  describe('setDrawingTool', () => {
    it('should change drawing tool', () => {
      const { setDrawingTool } = useInvestigationsStore.getState();
      setDrawingTool('rectangle');

      expect(useInvestigationsStore.getState().drawingTool).toBe('rectangle');
    });
  });

  describe('setDrawColor', () => {
    it('should change draw color', () => {
      const { setDrawColor } = useInvestigationsStore.getState();
      setDrawColor('#3b82f6');

      expect(useInvestigationsStore.getState().drawColor).toBe('#3b82f6');
    });
  });

  describe('setDrawSize', () => {
    it('should change draw size', () => {
      const { setDrawSize } = useInvestigationsStore.getState();
      setDrawSize(8);

      expect(useInvestigationsStore.getState().drawSize).toBe(8);
    });
  });

  // ============================================
  // Selection Tests
  // ============================================

  describe('selectNode', () => {
    it('should select a single node', () => {
      const { selectNode } = useInvestigationsStore.getState();
      selectNode('node-1');

      expect(useInvestigationsStore.getState().selectedNodeIds).toContain('node-1');
    });

    it('should toggle selection with multiSelect', () => {
      useInvestigationsStore.setState({ selectedNodeIds: new Set(['node-1']) });

      const { selectNode } = useInvestigationsStore.getState();
      selectNode('node-2', true);

      const selected = useInvestigationsStore.getState().selectedNodeIds;
      expect(selected).toContain('node-1');
      expect(selected).toContain('node-2');
    });

    it('should deselect when clicking selected node with multiSelect', () => {
      useInvestigationsStore.setState({ selectedNodeIds: new Set(['node-1', 'node-2']) });

      const { selectNode } = useInvestigationsStore.getState();
      selectNode('node-1', true);

      expect(useInvestigationsStore.getState().selectedNodeIds).not.toContain('node-1');
    });
  });

  describe('selectByMarquee', () => {
    it('should select nodes within bounds', () => {
      useInvestigationsStore.setState({
        nodes: [
          makeNode({ x: 50, y: 50, width: 100, height: 50, record_id: 'node-1' }),
          makeNode({ x: 200, y: 200, width: 100, height: 50, record_id: 'node-2' }),
        ],
      });

      const { selectByMarquee } = useInvestigationsStore.getState();
      selectByMarquee({ x1: 0, y1: 0, x2: 180, y2: 180 });

      const selected = useInvestigationsStore.getState().selectedNodeIds;
      expect(selected).toContain('node-1');
      expect(selected).not.toContain('node-2');
    });
  });

  describe('clearSelection', () => {
    it('should clear all selections', () => {
      useInvestigationsStore.setState({
        selectedNodeIds: new Set(['node-1']),
        selectedConnectionId: 'conn-1',
        selectedDrawingIds: new Set(['draw-1']),
      });

      const { clearSelection } = useInvestigationsStore.getState();
      clearSelection();

      const state = useInvestigationsStore.getState();
      expect(state.selectedNodeIds.size).toBe(0);
      expect(state.selectedConnectionId).toBeNull();
      expect(state.selectedDrawingIds.size).toBe(0);
    });
  });

  // ============================================
  // Node Actions Tests
  // ============================================

  describe('addNode', () => {
    it('should add node to canvas', async () => {
      const mockNode = makeNode();
      useInvestigationsStore.setState({ currentInvestigation: makeInvestigation() });
      vi.mocked(investigationsApi.addNode).mockResolvedValue({ node: mockNode, restored: false });

      const { addNode } = useInvestigationsStore.getState();
      const result = await addNode({
        entity_type: 'person',
        entity_id: 'person-1',
        x: 100,
        y: 100,
        width: 200,
        height: 80,
      });

      expect(result).toEqual(mockNode);
      expect(useInvestigationsStore.getState().nodes).toContainEqual(mockNode);
      // a new node brings nothing else: no refetch
      expect(investigationsApi.getGraph).not.toHaveBeenCalled();
    });

    // D-14: restoring a removed node brings back the connections its removal took (the server's
    // deletion ledger, INVS-13), which the answer does not carry: the restorer's canvas showed
    // them only on its next refetch. It refetches the graph now.
    it('shows the connections a restored node brings back', async () => {
      const restored = makeNode({ record_id: 'node-1' });
      const other = makeNode({ record_id: 'node-2', entity_id: 'person-2' });
      const connection = makeConnection({ record_id: 'conn-back', from_node_id: 'node-1', to_node_id: 'node-2' });
      useInvestigationsStore.setState({ currentInvestigation: makeInvestigation(), nodes: [other], connections: [] });
      vi.mocked(investigationsApi.addNode).mockResolvedValue({ node: restored, restored: true });
      vi.mocked(investigationsApi.getGraph).mockResolvedValue(
        makeGraph({ nodes: [other, restored], connections: [connection] }),
      );

      const result = await useInvestigationsStore.getState().addNode({ entity_type: 'person', entity_id: 'person-1' });

      expect(result).toEqual(restored);
      expect(investigationsApi.getGraph).toHaveBeenCalledTimes(1);
      const state = useInvestigationsStore.getState();
      expect(state.connections).toEqual([connection]);
      expect(state.nodes.map((n) => n.record_id).sort()).toEqual(['node-1', 'node-2']);
    });

    it('keeps a restored node on the canvas when the refetch fails', async () => {
      const consoleError = vi.spyOn(console, 'error').mockImplementation(() => {});
      const restored = makeNode({ record_id: 'node-1' });
      useInvestigationsStore.setState({ currentInvestigation: makeInvestigation(), nodes: [], connections: [] });
      vi.mocked(investigationsApi.addNode).mockResolvedValue({ node: restored, restored: true });
      vi.mocked(investigationsApi.getGraph).mockRejectedValue(new Error('Refresh failed'));

      await expect(
        useInvestigationsStore.getState().addNode({ entity_type: 'person', entity_id: 'person-1' }),
      ).resolves.toEqual(restored);

      expect(useInvestigationsStore.getState().nodes).toEqual([restored]);
      expect(useInvestigationsStore.getState().error).toBeNull();
      consoleError.mockRestore();
    });

    it('should throw error when no investigation is loaded', async () => {
      const { addNode } = useInvestigationsStore.getState();

      await expect(addNode({
        entity_type: 'person',
        entity_id: 'person-1',
        x: 100,
        y: 100,
        width: 200,
        height: 80,
      })).rejects.toThrow('No investigation selected');
    });
  });

  describe('deleteNode', () => {
    it('should remove node and its connections', async () => {
      const node1 = makeNode({ record_id: 'node-1' });
      const node2 = makeNode({ record_id: 'node-2' });
      const connection = makeConnection({ from_node_id: 'node-1', to_node_id: 'node-2' });

      useInvestigationsStore.setState({
        currentInvestigation: makeInvestigation(),
        nodes: [node1, node2],
        connections: [connection],
      });

      vi.mocked(investigationsApi.deleteNode).mockResolvedValue(undefined);

      const { deleteNode } = useInvestigationsStore.getState();
      await deleteNode('node-1');

      const state = useInvestigationsStore.getState();
      expect(state.nodes).not.toContainEqual(node1);
      expect(state.nodes).toContainEqual(node2);
      expect(state.connections).toEqual([]);
    });
  });

  describe('updateNodePosition', () => {
    it('should update node position locally', () => {
      useInvestigationsStore.setState({
        nodes: [makeNode({ x: 0, y: 0 })],
      });

      const { updateNodePosition } = useInvestigationsStore.getState();
      updateNodePosition('node-1', 200, 300);

      expect(useInvestigationsStore.getState().nodes).toEqual([
        expect.objectContaining({ record_id: 'node-1', x: 200, y: 300 }),
      ]);
    });
  });

  // ============================================
  // Connection Actions Tests
  // ============================================

  describe('startConnection', () => {
    it('should set connectFrom state', () => {
      const { startConnection } = useInvestigationsStore.getState();
      startConnection('node-1', 'right');

      expect(useInvestigationsStore.getState().connectFrom).toEqual({
        nodeId: 'node-1',
        anchor: 'right',
      });
    });
  });

  describe('cancelConnection', () => {
    it('should clear connectFrom state', () => {
      useInvestigationsStore.setState({ connectFrom: { nodeId: 'node-1', anchor: 'right' } });

      const { cancelConnection } = useInvestigationsStore.getState();
      cancelConnection();

      expect(useInvestigationsStore.getState().connectFrom).toBeNull();
    });
  });

  describe('createConnection', () => {
    it('should create connection with default styles', async () => {
      const mockConnection = makeConnection();
      useInvestigationsStore.setState({
        currentInvestigation: makeInvestigation(),
        connectFrom: { nodeId: 'node-1', anchor: 'right' },
      });
      vi.mocked(investigationsApi.createConnection).mockResolvedValue(mockConnection);

      const { createConnection } = useInvestigationsStore.getState();
      const result = await createConnection({
        from_node_id: 'node-1',
        to_node_id: 'node-2',
        from_side: 'right',
        to_side: 'left',
      });

      expect(investigationsApi.createConnection).toHaveBeenCalledWith('inv-1', {
        from_node_id: 'node-1',
        to_node_id: 'node-2',
        from_side: 'right',
        to_side: 'left',
        style: 'solid',
        color: '#6366f1',
        thickness: 2,
        arrow_type: 'forward',
        path_type: 'curved',
      });
      expect(result).toEqual(mockConnection);
      expect(useInvestigationsStore.getState().connections).toContainEqual(mockConnection);
      expect(useInvestigationsStore.getState().connectFrom).toBeNull();
    });
  });

  // ============================================
  // Drawing Actions Tests
  // ============================================

  describe('addDrawing', () => {
    it('should add drawing to canvas', async () => {
      const mockDrawing = makeDrawing();
      useInvestigationsStore.setState({ currentInvestigation: makeInvestigation() });
      vi.mocked(investigationsApi.addDrawing).mockResolvedValue(mockDrawing);

      const { addDrawing } = useInvestigationsStore.getState();
      const result = await addDrawing({
        tool: 'pencil',
        points: [{ x: 0, y: 0 }, { x: 100, y: 100 }],
        color: '#ef4444',
        size: 4,
        thickness: 4,
      });

      expect(result).toEqual(mockDrawing);
      expect(useInvestigationsStore.getState().drawings).toContainEqual(mockDrawing);
    });
  });

  // ============================================
  // WebSocket Handler Tests
  // ============================================

  describe('handleNodeAdded', () => {
    it('should add node from WebSocket event', () => {
      const node = makeNode();

      const { handleNodeAdded } = useInvestigationsStore.getState();
      handleNodeAdded(node, 'other-user');

      expect(useInvestigationsStore.getState().nodes).toContainEqual(node);
    });

    it('should not duplicate existing node', () => {
      const node = makeNode();
      useInvestigationsStore.setState({ nodes: [node] });

      const { handleNodeAdded } = useInvestigationsStore.getState();
      handleNodeAdded(node, 'other-user');

      expect(useInvestigationsStore.getState().nodes).toHaveLength(1);
    });
  });

  describe('handleNodeMoved', () => {
    it('should update node position from WebSocket event', () => {
      useInvestigationsStore.setState({ nodes: [makeNode()] });

      const { handleNodeMoved } = useInvestigationsStore.getState();
      handleNodeMoved('node-1', 500, 600, 5, 'other-user');

      expect(useInvestigationsStore.getState().nodes).toEqual([
        expect.objectContaining({ record_id: 'node-1', x: 500, y: 600, z_index: 5 }),
      ]);
    });
  });

  describe('handleUserJoined', () => {
    it('should add user to online users', () => {
      const { handleUserJoined } = useInvestigationsStore.getState();
      handleUserJoined({ userId: 'user-2', username: 'TestUser' });

      expect(useInvestigationsStore.getState().onlineUsers).toEqual([
        { userId: 'user-2', username: 'TestUser', color: expect.any(String) },
      ]);
    });
  });

  describe('handleUserLeft', () => {
    it('should remove user from online users', () => {
      useInvestigationsStore.setState({
        onlineUsers: [{ userId: 'user-2', username: 'TestUser', color: '#ef4444' }],
      });

      const { handleUserLeft } = useInvestigationsStore.getState();
      handleUserLeft('user-2');

      expect(useInvestigationsStore.getState().onlineUsers).toHaveLength(0);
    });
  });

  describe('handleCursorMoved', () => {
    it('should update cursor position', () => {
      const { handleCursorMoved } = useInvestigationsStore.getState();
      handleCursorMoved('user-2', { x: 100, y: 200 });

      const cursor = useInvestigationsStore.getState().cursors.get('user-2');
      expect(cursor).toEqual({ x: 100, y: 200 });
    });
  });

  // ============================================
  // Statistics Tests
  // ============================================

  describe('loadStatistics', () => {
    it('should load statistics successfully', async () => {
      const mockStats = makeInvestigationStatistics();

      vi.mocked(investigationsApi.getInvestigationStats).mockResolvedValue(mockStats);

      const { loadStatistics } = useInvestigationsStore.getState();
      await loadStatistics();

      expect(useInvestigationsStore.getState().statistics).toEqual(mockStats);
    });
  });

  // ============================================
  // Error Handling Tests
  // ============================================

  describe('clearError', () => {
    it('should clear error state', () => {
      useInvestigationsStore.setState({ error: 'Some error' });

      const { clearError } = useInvestigationsStore.getState();
      clearError();

      expect(useInvestigationsStore.getState().error).toBeNull();
    });
  });

  // ============================================
  // Additional Tests for Coverage
  // ============================================

  describe('searchInvestigations', () => {
    it('should search investigations successfully', async () => {
      const mockInvestigations = [makeInvestigation()];
      const mockPagination = { total: 1, per_page: 20, current_page: 1, last_page: 1, from: 1, to: 1 };

      vi.mocked(investigationsApi.searchInvestigations).mockResolvedValue({
        investigations: mockInvestigations,
        pagination: mockPagination,
      });

      const { searchInvestigations } = useInvestigationsStore.getState();
      await searchInvestigations('test query');

      const state = useInvestigationsStore.getState();
      expect(state.investigations).toEqual(mockInvestigations);
      expect(state.listLoading).toBe(false);
    });

    it('should search with folder filter', async () => {
      vi.mocked(investigationsApi.searchInvestigations).mockResolvedValue({
        investigations: [],
        pagination: { total: 0, per_page: 20, current_page: 1, last_page: 1, from: 0, to: 0 },
      });

      const { searchInvestigations } = useInvestigationsStore.getState();
      await searchInvestigations('test', 1, 'folder-1');

      expect(investigationsApi.searchInvestigations).toHaveBeenCalledWith({
        q: 'test',
        page: 1,
        folder_id: 'folder-1',
      });
    });

    it('should handle search error', async () => {
      vi.mocked(investigationsApi.searchInvestigations).mockRejectedValue(new Error('Search failed'));

      const { searchInvestigations } = useInvestigationsStore.getState();
      await searchInvestigations('test');

      expect(useInvestigationsStore.getState().error).toBe('Search failed');
    });
  });

  describe('updateInvestigation', () => {
    it('should update investigation successfully', async () => {
      const investigation = makeInvestigation();
      const updatedInvestigation = { ...investigation, title: 'Updated Title' };

      useInvestigationsStore.setState({
        investigations: [investigation],
        currentInvestigation: investigation,
      });

      vi.mocked(investigationsApi.updateInvestigation).mockResolvedValue(updatedInvestigation);

      const { updateInvestigation } = useInvestigationsStore.getState();
      const result = await updateInvestigation('inv-1', { title: 'Updated Title' });

      expect(result?.title).toBe('Updated Title');
      expect(useInvestigationsStore.getState().investigations).toEqual([updatedInvestigation]);
      expect(useInvestigationsStore.getState().currentInvestigation?.title).toBe('Updated Title');
    });

    it('should return null on update error', async () => {
      vi.mocked(investigationsApi.updateInvestigation).mockRejectedValue(new Error('Update failed'));

      const { updateInvestigation } = useInvestigationsStore.getState();
      const result = await updateInvestigation('inv-1', { title: 'Updated' });

      expect(result).toBeNull();
      expect(useInvestigationsStore.getState().error).toBe('Update failed');
    });

    it('should handle non-Error exceptions', async () => {
      vi.mocked(investigationsApi.updateInvestigation).mockRejectedValue('String error');

      const { updateInvestigation } = useInvestigationsStore.getState();
      await updateInvestigation('inv-1', { title: 'Test' });

      expect(useInvestigationsStore.getState().error).toBe('Failed to update investigation');
    });
  });

  describe('loadGraph', () => {
    it('should load graph data successfully', async () => {
      const mockNodes = [makeNode()];
      const mockConnections = [makeConnection()];
      const mockDrawings = [makeDrawing()];

      vi.mocked(investigationsApi.getGraph).mockResolvedValue(
        makeGraph({ nodes: mockNodes, connections: mockConnections, drawings: mockDrawings }),
      );

      const { loadGraph } = useInvestigationsStore.getState();
      await loadGraph('inv-1');

      const state = useInvestigationsStore.getState();
      expect(state.nodes).toEqual(mockNodes);
      expect(state.connections).toEqual(mockConnections);
      expect(state.drawings).toEqual(mockDrawings);
      expect(state.graphLoading).toBe(false);
    });

    it('should clear selection when loading graph', async () => {
      useInvestigationsStore.setState({
        selectedNodeIds: new Set(['node-1']),
        selectedConnectionId: 'conn-1',
        selectedDrawingIds: new Set(['draw-1']),
      });

      vi.mocked(investigationsApi.getGraph).mockResolvedValue(makeGraph());

      const { loadGraph } = useInvestigationsStore.getState();
      await loadGraph('inv-1');

      const state = useInvestigationsStore.getState();
      expect(state.selectedNodeIds.size).toBe(0);
      expect(state.selectedConnectionId).toBeNull();
      expect(state.selectedDrawingIds.size).toBe(0);
    });

    it('should handle load graph error', async () => {
      vi.mocked(investigationsApi.getGraph).mockRejectedValue(new Error('Failed'));

      const { loadGraph } = useInvestigationsStore.getState();
      await loadGraph('inv-1');

      expect(useInvestigationsStore.getState().error).toBe('Failed');
    });
  });

  describe('loadTimeline', () => {
    it('should load timeline data successfully', async () => {
      const mockTimeline = makeTimeline({
        events: [
          {
            node_id: 'node-1',
            entity_type: 'event',
            entity_id: 'event-1',
            date: '2024-01-01',
            date_field: 'start_date',
            label: 'Kick-off',
            x: 100,
            y: 100,
          },
        ],
        count: 1,
        date_range: { min: '2024-01-01', max: '2024-01-01', span_days: 0 },
      });

      vi.mocked(investigationsApi.getTimeline).mockResolvedValue(mockTimeline);

      const { loadTimeline } = useInvestigationsStore.getState();
      await loadTimeline('inv-1', { group_by: 'day' });

      expect(useInvestigationsStore.getState().timelineData).toEqual(mockTimeline);
      expect(useInvestigationsStore.getState().timelineLoading).toBe(false);
    });

    it('should handle timeline error silently', async () => {
      const consoleError = vi.spyOn(console, 'error').mockImplementation(() => {});
      vi.mocked(investigationsApi.getTimeline).mockRejectedValue(new Error('Timeline failed'));

      const { loadTimeline } = useInvestigationsStore.getState();
      await loadTimeline('inv-1');

      expect(useInvestigationsStore.getState().timelineLoading).toBe(false);
      consoleError.mockRestore();
    });
  });

  describe('refreshGraphData', () => {
    it('should refresh graph data when investigation is loaded', async () => {
      useInvestigationsStore.setState({
        currentInvestigation: makeInvestigation(),
      });

      vi.mocked(investigationsApi.getGraph).mockResolvedValue(makeGraph({ nodes: [makeNode()] }));

      const { refreshGraphData } = useInvestigationsStore.getState();
      await refreshGraphData();

      expect(useInvestigationsStore.getState().nodes).toHaveLength(1);
    });

    it('should do nothing when no investigation is loaded', async () => {
      const { refreshGraphData } = useInvestigationsStore.getState();
      await refreshGraphData();

      expect(investigationsApi.getGraph).not.toHaveBeenCalled();
    });

    it('should throw error on failure', async () => {
      const consoleError = vi.spyOn(console, 'error').mockImplementation(() => {});
      useInvestigationsStore.setState({
        currentInvestigation: makeInvestigation(),
      });

      vi.mocked(investigationsApi.getGraph).mockRejectedValue(new Error('Refresh failed'));

      const { refreshGraphData } = useInvestigationsStore.getState();
      await expect(refreshGraphData()).rejects.toThrow('Refresh failed');
      consoleError.mockRestore();
    });
  });

  describe('saveCanvasState', () => {
    it('should save canvas state when investigation is loaded', async () => {
      useInvestigationsStore.setState({
        currentInvestigation: makeInvestigation(),
        viewport: { x: 100, y: 200 },
        zoom: 1.5,
      });

      vi.mocked(investigationsApi.updateCanvasState).mockResolvedValue({ zoom: 1.5, panX: 100, panY: 200 });

      const { saveCanvasState } = useInvestigationsStore.getState();
      await saveCanvasState();

      expect(investigationsApi.updateCanvasState).toHaveBeenCalledWith('inv-1', {
        zoom: 1.5,
        panX: 100,
        panY: 200,
      });
    });

    it('should do nothing when no investigation is loaded', async () => {
      const { saveCanvasState } = useInvestigationsStore.getState();
      await saveCanvasState();

      expect(investigationsApi.updateCanvasState).not.toHaveBeenCalled();
    });

    it('should handle error silently', async () => {
      const consoleError = vi.spyOn(console, 'error').mockImplementation(() => {});
      useInvestigationsStore.setState({
        currentInvestigation: makeInvestigation(),
      });

      vi.mocked(investigationsApi.updateCanvasState).mockRejectedValue(new Error('Failed'));

      const { saveCanvasState } = useInvestigationsStore.getState();
      await saveCanvasState();

      expect(consoleError).toHaveBeenCalled();
      consoleError.mockRestore();
    });
  });

  // The pan the API saves (InvestigationsPlugin::PAN_LIMIT, owner's answer 2026-12-06): every pan
  // that shows the canvas lies within 4 * (100000 + 800) + 10000 = 413200; panning was unbounded,
  // so a view past what the API takes could not be saved
  describe('setViewport bounds', () => {
    it('keeps every pan that shows the canvas and clamps to the pan the API saves', async () => {
      useInvestigationsStore.setState({ currentInvestigation: makeInvestigation(), zoom: 4 });
      vi.mocked(investigationsApi.updateCanvasState).mockResolvedValue({});
      const { setViewport } = useInvestigationsStore.getState();

      // a node at the right edge at zoom 4, and the left edge at the far side of a wide view
      setViewport({ x: -403200, y: 410000 });
      expect(useInvestigationsStore.getState().viewport).toEqual({ x: -403200, y: 410000 });

      // the limit itself
      setViewport({ x: 413200, y: -413200 });
      expect(useInvestigationsStore.getState().viewport).toEqual({ x: 413200, y: -413200 });

      // past it (a drag that went on), and a non-number: clamped, and saved as clamped
      setViewport({ x: -900000, y: Number.NaN });
      expect(useInvestigationsStore.getState().viewport).toEqual({ x: -413200, y: 0 });
      await useInvestigationsStore.getState().saveCanvasState();
      expect(investigationsApi.updateCanvasState).toHaveBeenLastCalledWith('inv-1', { zoom: 4, panX: -413200, panY: 0 });
    });
  });

  describe('applyLayout', () => {
    it('should apply layout and update node positions', async () => {
      const node1 = makeNode({ record_id: 'node-1', x: 0, y: 0 });
      const node2 = makeNode({ record_id: 'node-2', x: 0, y: 0 });

      useInvestigationsStore.setState({
        currentInvestigation: makeInvestigation(),
        nodes: [node1, node2],
      });

      vi.mocked(investigationsApi.applyLayout).mockResolvedValue({
        positions: {
          'node-1': { x: 100, y: 100 },
          'node-2': { x: 200, y: 200 },
        },
        layout_type: 'force-directed',
        node_count: 2,
      });

      const { applyLayout } = useInvestigationsStore.getState();
      await applyLayout('force-directed');

      const state = useInvestigationsStore.getState();
      expect(state.nodes.find(n => n.record_id === 'node-1')?.x).toBe(100);
      expect(state.nodes.find(n => n.record_id === 'node-2')?.x).toBe(200);
    });

    it('should handle invalid layout response', async () => {
      useInvestigationsStore.setState({
        currentInvestigation: makeInvestigation(),
      });

      vi.mocked(investigationsApi.applyLayout).mockResolvedValue(null as unknown as Awaited<ReturnType<typeof investigationsApi.applyLayout>>);

      const { applyLayout } = useInvestigationsStore.getState();
      await applyLayout('force-directed');

      expect(useInvestigationsStore.getState().error).toBe('Invalid layout response from server');
    });

    it('should do nothing when no investigation is loaded', async () => {
      const { applyLayout } = useInvestigationsStore.getState();
      await applyLayout('force-directed');

      expect(investigationsApi.applyLayout).not.toHaveBeenCalled();
    });
  });

  describe('setConnectionDefaults', () => {
    it('should update connection defaults', () => {
      const { setConnectionDefaults } = useInvestigationsStore.getState();
      setConnectionDefaults({
        style: 'dashed',
        color: '#ff0000',
        thickness: 4,
        arrowType: 'both',
        pathType: 'straight',
      });

      const state = useInvestigationsStore.getState();
      expect(state.connectionStyle).toBe('dashed');
      expect(state.connectionColor).toBe('#ff0000');
      expect(state.connectionThickness).toBe(4);
      expect(state.connectionArrowType).toBe('both');
      expect(state.connectionPathType).toBe('straight');
    });

    it('should partially update connection defaults', () => {
      const { setConnectionDefaults } = useInvestigationsStore.getState();
      setConnectionDefaults({ color: '#00ff00' });

      const state = useInvestigationsStore.getState();
      expect(state.connectionColor).toBe('#00ff00');
      expect(state.connectionStyle).toBe('solid'); // Unchanged
    });
  });

  describe('setIsPanning', () => {
    it('should set panning state', () => {
      const { setIsPanning } = useInvestigationsStore.getState();
      setIsPanning(true);

      expect(useInvestigationsStore.getState().isPanning).toBe(true);
    });
  });

  describe('setDrawColor validation', () => {
    it('should accept valid hex colors', () => {
      const { setDrawColor } = useInvestigationsStore.getState();
      setDrawColor('#abc');
      expect(useInvestigationsStore.getState().drawColor).toBe('#abc');

      setDrawColor('#AABBCC');
      expect(useInvestigationsStore.getState().drawColor).toBe('#AABBCC');
    });

    it('should accept valid rgb colors', () => {
      const { setDrawColor } = useInvestigationsStore.getState();
      setDrawColor('rgb(255, 128, 0)');
      expect(useInvestigationsStore.getState().drawColor).toBe('rgb(255, 128, 0)');
    });

    it('should default invalid colors to black', () => {
      const { setDrawColor } = useInvestigationsStore.getState();
      setDrawColor('invalid-color');
      expect(useInvestigationsStore.getState().drawColor).toBe('#000000');
    });
  });

  describe('setDrawSize bounds', () => {
    it('should clamp size to minimum 1', () => {
      const { setDrawSize } = useInvestigationsStore.getState();
      setDrawSize(0);
      expect(useInvestigationsStore.getState().drawSize).toBe(1);

      setDrawSize(-5);
      expect(useInvestigationsStore.getState().drawSize).toBe(1);
    });

    it('should clamp size to maximum 50', () => {
      const { setDrawSize } = useInvestigationsStore.getState();
      setDrawSize(100);
      expect(useInvestigationsStore.getState().drawSize).toBe(50);
    });

    it('should handle non-finite values', () => {
      const { setDrawSize } = useInvestigationsStore.getState();
      setDrawSize(NaN);
      expect(useInvestigationsStore.getState().drawSize).toBe(2);

      // Infinity is treated as non-finite and defaults to 2, then clamped
      setDrawSize(Infinity);
      // Number.isFinite(Infinity) is false, so it defaults to 2
      expect(useInvestigationsStore.getState().drawSize).toBe(2);
    });
  });

  describe('selectConnection', () => {
    it('should select connection and clear other selections', () => {
      useInvestigationsStore.setState({
        selectedNodeIds: new Set(['node-1']),
        selectedDrawingIds: new Set(['draw-1']),
      });

      const { selectConnection } = useInvestigationsStore.getState();
      selectConnection('conn-1');

      const state = useInvestigationsStore.getState();
      expect(state.selectedConnectionId).toBe('conn-1');
      expect(state.selectedNodeIds.size).toBe(0);
      expect(state.selectedDrawingIds.size).toBe(0);
    });
  });

  describe('selectDrawing', () => {
    it('should select drawing and clear other selections', () => {
      useInvestigationsStore.setState({
        selectedNodeIds: new Set(['node-1']),
        selectedConnectionId: 'conn-1',
      });

      const { selectDrawing } = useInvestigationsStore.getState();
      selectDrawing('draw-1');

      const state = useInvestigationsStore.getState();
      expect(state.selectedDrawingIds).toContain('draw-1');
      expect(state.selectedNodeIds.size).toBe(0);
      expect(state.selectedConnectionId).toBeNull();
    });

    it('should toggle drawing selection with multiSelect', () => {
      useInvestigationsStore.setState({
        selectedDrawingIds: new Set(['draw-1']),
      });

      const { selectDrawing } = useInvestigationsStore.getState();
      selectDrawing('draw-2', true);

      const state = useInvestigationsStore.getState();
      expect(state.selectedDrawingIds).toContain('draw-1');
      expect(state.selectedDrawingIds).toContain('draw-2');
    });
  });

  describe('deleteSelected', () => {
    it('should delete all selected items', async () => {
      const node = makeNode();
      const connection = makeConnection();
      const drawing = makeDrawing();

      useInvestigationsStore.setState({
        currentInvestigation: makeInvestigation(),
        nodes: [node],
        connections: [connection],
        drawings: [drawing],
        selectedNodeIds: new Set(['node-1']),
        selectedConnectionId: 'conn-1',
        selectedDrawingIds: new Set(['draw-1']),
      });

      vi.mocked(investigationsApi.deleteNode).mockResolvedValue(undefined);
      vi.mocked(investigationsApi.deleteConnection).mockResolvedValue(undefined);
      vi.mocked(investigationsApi.deleteDrawing).mockResolvedValue(undefined);

      const { deleteSelected } = useInvestigationsStore.getState();
      await deleteSelected();

      const state = useInvestigationsStore.getState();
      expect(state.selectedNodeIds.size).toBe(0);
      expect(state.selectedConnectionId).toBeNull();
      expect(state.selectedDrawingIds.size).toBe(0);
    });

    it('should do nothing when no investigation is loaded', async () => {
      const { deleteSelected } = useInvestigationsStore.getState();
      await deleteSelected();

      expect(investigationsApi.deleteNode).not.toHaveBeenCalled();
    });
  });

  describe('updateNode', () => {
    it('should update node with optimistic update', async () => {
      const node = makeNode();
      useInvestigationsStore.setState({
        currentInvestigation: makeInvestigation(),
        nodes: [node],
      });

      vi.mocked(investigationsApi.updateNode).mockResolvedValue({ ...node, x: 500, y: 600 });

      const { updateNode } = useInvestigationsStore.getState();
      await updateNode('node-1', { x: 500, y: 600 });

      const state = useInvestigationsStore.getState();
      expect(state.nodes).toEqual([{ ...node, x: 500, y: 600 }]);
    });

    it('keeps a restricted node once and as it is shown when its move is answered with it', async () => {
      // the API answers a change with the node as this person may see it (2026-12-24): flat, not { node, can_access }
      const restricted = makeNode({ label_override: null, notes: null, tags: null, display_label: 'Restricted Entity', can_access: false, display_mode: 'restricted' });
      const other = makeNode({ record_id: 'node-2' });
      useInvestigationsStore.setState({ currentInvestigation: makeInvestigation(), nodes: [restricted, other] });
      vi.mocked(investigationsApi.updateNode).mockResolvedValue({ ...restricted, x: 500, y: 600 });

      await useInvestigationsStore.getState().updateNode('node-1', { x: 500, y: 600 });

      expect(useInvestigationsStore.getState().nodes).toEqual([{ ...restricted, x: 500, y: 600 }, other]);
    });

    it('should rollback on error', async () => {
      const node = makeNode({ x: 100, y: 100 });
      useInvestigationsStore.setState({
        currentInvestigation: makeInvestigation(),
        nodes: [node],
      });

      vi.mocked(investigationsApi.updateNode).mockRejectedValue(new Error('Failed'));

      const { updateNode } = useInvestigationsStore.getState();
      await updateNode('node-1', { x: 500, y: 600 });

      const state = useInvestigationsStore.getState();
      expect(state.nodes).toEqual([node]);
    });

    it('should do nothing when no investigation is loaded', async () => {
      const { updateNode } = useInvestigationsStore.getState();
      await updateNode('node-1', { x: 500 });

      expect(investigationsApi.updateNode).not.toHaveBeenCalled();
    });
  });

  describe('updateNodePosition bounds', () => {
    // The canvas the API takes for a node's position (InvestigationNode::POSITION_LIMIT, W4-20):
    // the SPA clamped to +-10000, so a node placed past 10000 (by a layout, another client) jumped
    // back to 10000 when dragged
    it('keeps every position the API takes and clamps to the same canvas', async () => {
      vi.useFakeTimers();
      try {
        useInvestigationsStore.setState({
          currentInvestigation: makeInvestigation(),
          nodes: [makeNode()],
        });
        vi.mocked(investigationsApi.updateNodePositions).mockResolvedValue({ updated: 1 });
        const { updateNodePosition } = useInvestigationsStore.getState();

        // inside the canvas, past the old 10000: kept, and sent as is
        updateNodePosition('node-1', 50000, -99999.5);
        expect(useInvestigationsStore.getState().nodes).toEqual([
          expect.objectContaining({ x: 50000, y: -99999.5 }),
        ]);
        await vi.advanceTimersByTimeAsync(400);
        expect(investigationsApi.updateNodePositions).toHaveBeenLastCalledWith('inv-1', [
          expect.objectContaining({ node_id: 'node-1', x: 50000, y: -99999.5 }),
        ]);

        // at the edges: kept
        updateNodePosition('node-1', 100000, -100000);
        expect(useInvestigationsStore.getState().nodes).toEqual([
          expect.objectContaining({ x: 100000, y: -100000 }),
        ]);

        // past them: clamped to the edge the API takes, never past it
        updateNodePosition('node-1', 250000, -250000);
        expect(useInvestigationsStore.getState().nodes).toEqual([
          expect.objectContaining({ x: 100000, y: -100000 }),
        ]);
        await vi.advanceTimersByTimeAsync(400);
        expect(investigationsApi.updateNodePositions).toHaveBeenLastCalledWith('inv-1', [
          expect.objectContaining({ node_id: 'node-1', x: 100000, y: -100000 }),
        ]);
      } finally {
        vi.useRealTimers();
      }
    });

    it('should handle NaN positions', () => {
      useInvestigationsStore.setState({
        nodes: [makeNode()],
      });

      const { updateNodePosition } = useInvestigationsStore.getState();
      updateNodePosition('node-1', NaN, NaN);

      expect(useInvestigationsStore.getState().nodes).toEqual([
        expect.objectContaining({ x: 0, y: 0 }),
      ]);
    });
  });

  describe('bulkAddNodes', () => {
    it('should bulk add nodes successfully', async () => {
      useInvestigationsStore.setState({
        currentInvestigation: makeInvestigation(),
      });

      const newNodes = [makeNode(), makeNode({ record_id: 'node-2' })];
      vi.mocked(investigationsApi.bulkAddNodes).mockResolvedValue({
        nodes: newNodes,
        added: 2,
        skipped: 0,
      });

      const { bulkAddNodes } = useInvestigationsStore.getState();
      const result = await bulkAddNodes([
        { entity_type: 'person', entity_id: 'p1', x: 0, y: 0 },
        { entity_type: 'person', entity_id: 'p2', x: 100, y: 100 },
      ]);

      expect(result.added).toBe(2);
      expect(result.skipped).toBe(0);
      expect(useInvestigationsStore.getState().nodes).toHaveLength(2);
    });

    it('should return zeros when no investigation is loaded', async () => {
      const { bulkAddNodes } = useInvestigationsStore.getState();
      const result = await bulkAddNodes([]);

      expect(result).toEqual({ added: 0, skipped: 0 });
    });

    it('should handle bulk add error', async () => {
      useInvestigationsStore.setState({
        currentInvestigation: makeInvestigation(),
      });

      vi.mocked(investigationsApi.bulkAddNodes).mockRejectedValue(new Error('Bulk add failed'));

      const { bulkAddNodes } = useInvestigationsStore.getState();
      const result = await bulkAddNodes([]);

      expect(result).toEqual({ added: 0, skipped: 0 });
      expect(useInvestigationsStore.getState().error).toBe('Bulk add failed');
    });
  });

  describe('updateConnection', () => {
    it('should update connection with optimistic update', async () => {
      const connection = makeConnection();
      useInvestigationsStore.setState({
        currentInvestigation: makeInvestigation(),
        connections: [connection],
      });

      vi.mocked(investigationsApi.updateConnection).mockResolvedValue({ ...connection, color: '#ff0000' });

      const { updateConnection } = useInvestigationsStore.getState();
      await updateConnection('conn-1', { color: '#ff0000' });

      expect(useInvestigationsStore.getState().connections).toEqual([{ ...connection, color: '#ff0000' }]);
    });

    it('should rollback on error', async () => {
      const connection = makeConnection({ color: '#000000' });
      useInvestigationsStore.setState({
        currentInvestigation: makeInvestigation(),
        connections: [connection],
      });

      vi.mocked(investigationsApi.updateConnection).mockRejectedValue(new Error('Failed'));

      const { updateConnection } = useInvestigationsStore.getState();
      await updateConnection('conn-1', { color: '#ff0000' });

      expect(useInvestigationsStore.getState().connections).toEqual([connection]);
    });
  });

  describe('deleteConnection', () => {
    it('should delete connection with optimistic update', async () => {
      const connection = makeConnection();
      useInvestigationsStore.setState({
        currentInvestigation: makeInvestigation(),
        connections: [connection],
        selectedConnectionId: 'conn-1',
      });

      vi.mocked(investigationsApi.deleteConnection).mockResolvedValue(undefined);

      const { deleteConnection } = useInvestigationsStore.getState();
      await deleteConnection('conn-1');

      const state = useInvestigationsStore.getState();
      expect(state.connections).toHaveLength(0);
      expect(state.selectedConnectionId).toBeNull();
    });

    it('should rollback on error', async () => {
      const connection = makeConnection();
      useInvestigationsStore.setState({
        currentInvestigation: makeInvestigation(),
        connections: [connection],
        selectedConnectionId: 'conn-1',
      });

      vi.mocked(investigationsApi.deleteConnection).mockRejectedValue(new Error('Failed'));

      const { deleteConnection } = useInvestigationsStore.getState();
      await deleteConnection('conn-1');

      const state = useInvestigationsStore.getState();
      expect(state.connections).toHaveLength(1);
      expect(state.selectedConnectionId).toBe('conn-1');
    });
  });

  describe('updateDrawing', () => {
    it('should update drawing with optimistic update', async () => {
      const drawing = makeDrawing();
      useInvestigationsStore.setState({
        currentInvestigation: makeInvestigation(),
        drawings: [drawing],
      });

      vi.mocked(investigationsApi.updateDrawing).mockResolvedValue({ ...drawing, color: '#00ff00' });

      const { updateDrawing } = useInvestigationsStore.getState();
      await updateDrawing('draw-1', { color: '#00ff00' });

      expect(useInvestigationsStore.getState().drawings).toEqual([{ ...drawing, color: '#00ff00' }]);
    });

    it('should rollback on error', async () => {
      const drawing = makeDrawing({ color: '#ff0000' });
      useInvestigationsStore.setState({
        currentInvestigation: makeInvestigation(),
        drawings: [drawing],
      });

      vi.mocked(investigationsApi.updateDrawing).mockRejectedValue(new Error('Failed'));

      const { updateDrawing } = useInvestigationsStore.getState();
      await updateDrawing('draw-1', { color: '#00ff00' });

      expect(useInvestigationsStore.getState().drawings).toEqual([drawing]);
    });
  });

  describe('deleteDrawing', () => {
    it('should delete drawing with optimistic update', async () => {
      const drawing = makeDrawing();
      useInvestigationsStore.setState({
        currentInvestigation: makeInvestigation(),
        drawings: [drawing],
        selectedDrawingIds: new Set(['draw-1']),
      });

      vi.mocked(investigationsApi.deleteDrawing).mockResolvedValue(undefined);

      const { deleteDrawing } = useInvestigationsStore.getState();
      await deleteDrawing('draw-1');

      const state = useInvestigationsStore.getState();
      expect(state.drawings).toHaveLength(0);
      expect(state.selectedDrawingIds.has('draw-1')).toBe(false);
    });

    it('should rollback on error', async () => {
      const drawing = makeDrawing();
      useInvestigationsStore.setState({
        currentInvestigation: makeInvestigation(),
        drawings: [drawing],
        selectedDrawingIds: new Set(['draw-1']),
      });

      vi.mocked(investigationsApi.deleteDrawing).mockRejectedValue(new Error('Failed'));

      const { deleteDrawing } = useInvestigationsStore.getState();
      await deleteDrawing('draw-1');

      const state = useInvestigationsStore.getState();
      expect(state.drawings).toHaveLength(1);
      expect(state.selectedDrawingIds.has('draw-1')).toBe(true);
    });
  });

  describe('batchSaveDrawings', () => {
    it('should batch save drawings successfully', async () => {
      const existingDrawing = makeDrawing({ record_id: 'draw-existing' });
      const updatedDrawing = makeDrawing({ record_id: 'draw-1', color: '#00ff00' });

      useInvestigationsStore.setState({
        currentInvestigation: makeInvestigation(),
        drawings: [existingDrawing],
      });

      vi.mocked(investigationsApi.batchUpdateDrawings).mockResolvedValue({
        drawings: [updatedDrawing],
        created: 0,
        updated: 1,
      });

      const { batchSaveDrawings } = useInvestigationsStore.getState();
      await batchSaveDrawings([
        { record_id: 'draw-1', tool: updatedDrawing.tool, points: updatedDrawing.points, color: '#00ff00' },
      ]);

      const state = useInvestigationsStore.getState();
      expect(state.drawings).toEqual([existingDrawing, updatedDrawing]);
    });

    it('should handle batch save error', async () => {
      useInvestigationsStore.setState({
        currentInvestigation: makeInvestigation(),
      });

      vi.mocked(investigationsApi.batchUpdateDrawings).mockRejectedValue(new Error('Batch failed'));

      const { batchSaveDrawings } = useInvestigationsStore.getState();
      await batchSaveDrawings([]);

      expect(useInvestigationsStore.getState().error).toBe('Batch failed');
    });
  });

  describe('WebSocket connection handlers', () => {
    it('handleConnectionAdded should add connection', () => {
      const connection = makeConnection();

      const { handleConnectionAdded } = useInvestigationsStore.getState();
      handleConnectionAdded(connection, 'other-user');

      expect(useInvestigationsStore.getState().connections).toContainEqual(connection);
    });

    it('handleConnectionAdded should not duplicate existing connection', () => {
      const connection = makeConnection();
      useInvestigationsStore.setState({ connections: [connection] });

      const { handleConnectionAdded } = useInvestigationsStore.getState();
      handleConnectionAdded(connection, 'other-user');

      expect(useInvestigationsStore.getState().connections).toHaveLength(1);
    });

    it('handleConnectionUpdated should update connection', () => {
      const connection = makeConnection({ color: '#000000' });
      useInvestigationsStore.setState({ connections: [connection] });

      const updatedConnection = { ...connection, color: '#ff0000' };
      const { handleConnectionUpdated } = useInvestigationsStore.getState();
      handleConnectionUpdated(updatedConnection, 'other-user');

      expect(useInvestigationsStore.getState().connections).toEqual([updatedConnection]);
    });

    it('handleConnectionRemoved should remove connection', () => {
      const connection = makeConnection();
      useInvestigationsStore.setState({
        connections: [connection],
        selectedConnectionId: 'conn-1',
      });

      const { handleConnectionRemoved } = useInvestigationsStore.getState();
      handleConnectionRemoved('conn-1', 'other-user');

      const state = useInvestigationsStore.getState();
      expect(state.connections).toHaveLength(0);
      expect(state.selectedConnectionId).toBeNull();
    });
  });

  describe('WebSocket drawing handlers', () => {
    it('handleDrawingAdded should add drawing', () => {
      const drawing = makeDrawing();

      const { handleDrawingAdded } = useInvestigationsStore.getState();
      handleDrawingAdded(drawing, 'other-user');

      expect(useInvestigationsStore.getState().drawings).toContainEqual(drawing);
    });

    it('handleDrawingAdded should not duplicate existing drawing', () => {
      const drawing = makeDrawing();
      useInvestigationsStore.setState({ drawings: [drawing] });

      const { handleDrawingAdded } = useInvestigationsStore.getState();
      handleDrawingAdded(drawing, 'other-user');

      expect(useInvestigationsStore.getState().drawings).toHaveLength(1);
    });

    it('handleDrawingUpdated should update drawing', () => {
      const drawing = makeDrawing({ color: '#000000' });
      useInvestigationsStore.setState({ drawings: [drawing] });

      const updatedDrawing = { ...drawing, color: '#ff0000' };
      const { handleDrawingUpdated } = useInvestigationsStore.getState();
      handleDrawingUpdated(updatedDrawing, 'other-user');

      expect(useInvestigationsStore.getState().drawings).toEqual([updatedDrawing]);
    });

    it('handleDrawingRemoved should remove drawing', () => {
      const drawing = makeDrawing();
      useInvestigationsStore.setState({
        drawings: [drawing],
        selectedDrawingIds: new Set(['draw-1']),
      });

      const { handleDrawingRemoved } = useInvestigationsStore.getState();
      handleDrawingRemoved('draw-1', 'other-user');

      const state = useInvestigationsStore.getState();
      expect(state.drawings).toHaveLength(0);
      expect(state.selectedDrawingIds.has('draw-1')).toBe(false);
    });
  });

  describe('handleNodeUpdated', () => {
    it('should update node from WebSocket event', () => {
      const node = makeNode();
      useInvestigationsStore.setState({ nodes: [node] });

      const updatedNode = { ...node, x: 500, y: 600 };
      const { handleNodeUpdated } = useInvestigationsStore.getState();
      handleNodeUpdated(updatedNode, 'other-user');

      expect(useInvestigationsStore.getState().nodes).toEqual([updatedNode]);
    });
  });

  describe('handleNodeRemoved', () => {
    it('should remove node and its connections', () => {
      const node1 = makeNode({ record_id: 'node-1' });
      const node2 = makeNode({ record_id: 'node-2' });
      const connection = makeConnection({ from_node_id: 'node-1', to_node_id: 'node-2' });

      useInvestigationsStore.setState({
        nodes: [node1, node2],
        connections: [connection],
        selectedNodeIds: new Set(['node-1']),
      });

      const { handleNodeRemoved } = useInvestigationsStore.getState();
      handleNodeRemoved('node-1', 'other-user');

      const state = useInvestigationsStore.getState();
      expect(state.nodes).toHaveLength(1);
      expect(state.connections).toHaveLength(0);
      expect(state.selectedNodeIds.has('node-1')).toBe(false);
    });
  });

  describe('handleCanvasStateUpdated', () => {
    it('should update viewport and zoom from WebSocket event', () => {
      const { handleCanvasStateUpdated } = useInvestigationsStore.getState();
      handleCanvasStateUpdated({ zoom: 2, panX: 100, panY: 200 }, 'other-user');

      const state = useInvestigationsStore.getState();
      expect(state.zoom).toBe(2);
      expect(state.viewport).toEqual({ x: 100, y: 200 });
    });
  });

  describe('loadInvestigation with visible_nodes', () => {
    it('should unwrap visible_nodes format', async () => {
      const investigation = makeInvestigation({
        visible_nodes: [
          {
            node: makeNode({ record_id: 'node-1' }),
            can_access: true,
            display_mode: 'full',
          },
        ] as unknown as InvestigationNode[],
      });

      vi.mocked(investigationsApi.getInvestigation).mockResolvedValue(investigation);

      const { loadInvestigation } = useInvestigationsStore.getState();
      await loadInvestigation('inv-1');

      expect(useInvestigationsStore.getState().nodes).toEqual([
        expect.objectContaining({ record_id: 'node-1', can_access: true, display_mode: 'full' }),
      ]);
    });

    it('should handle flat node format in visible_nodes', async () => {
      const flatNode = makeNode({ record_id: 'node-1' });
      const investigation = makeInvestigation({
        visible_nodes: [flatNode],
      });

      vi.mocked(investigationsApi.getInvestigation).mockResolvedValue(investigation);

      const { loadInvestigation } = useInvestigationsStore.getState();
      await loadInvestigation('inv-1');

      expect(useInvestigationsStore.getState().nodes).toEqual([flatNode]);
    });
  });

  describe('createConnection duplicate prevention', () => {
    it('should prevent duplicate connections', async () => {
      const existingConnection = makeConnection({
        from_node_id: 'node-1',
        to_node_id: 'node-2',
      });

      useInvestigationsStore.setState({
        currentInvestigation: makeInvestigation(),
        connections: [existingConnection],
      });

      const { createConnection } = useInvestigationsStore.getState();
      const result = await createConnection({
        from_node_id: 'node-1',
        to_node_id: 'node-2',
        from_side: 'right',
        to_side: 'left',
      });

      expect(result).toBeNull();
      expect(investigationsApi.createConnection).not.toHaveBeenCalled();
    });

    it('should prevent reverse duplicate connections', async () => {
      const existingConnection = makeConnection({
        from_node_id: 'node-1',
        to_node_id: 'node-2',
      });

      useInvestigationsStore.setState({
        currentInvestigation: makeInvestigation(),
        connections: [existingConnection],
      });

      const { createConnection } = useInvestigationsStore.getState();
      const result = await createConnection({
        from_node_id: 'node-2',
        to_node_id: 'node-1',
        from_side: 'left',
        to_side: 'right',
      });

      expect(result).toBeNull();
    });
  });

  describe('deleteInvestigation error handling', () => {
    it('should return null on error', async () => {
      vi.mocked(investigationsApi.deleteInvestigation).mockRejectedValue(new Error('Delete failed'));

      const { deleteInvestigation } = useInvestigationsStore.getState();
      const result = await deleteInvestigation('inv-1');

      expect(result).toBeNull();
      expect(investigationsApi.deleteInvestigation).toHaveBeenCalledWith('inv-1', false);
      expect(useInvestigationsStore.getState().error).toBe('Delete failed');
    });
  });

  describe('fitToContent with drawings', () => {
    it('should include drawings in bounds calculation', () => {
      useInvestigationsStore.setState({
        nodes: [],
        drawings: [
          makeDrawing({
            bounds: { left: 0, top: 0, right: 500, bottom: 500, width: 500, height: 500 },
          }),
        ],
      });

      const { fitToContent } = useInvestigationsStore.getState();
      fitToContent();

      const state = useInvestigationsStore.getState();
      expect(state.zoom).toBeLessThanOrEqual(1);
    });
  });

  describe('selectByMarquee with drawings', () => {
    it('should select drawings within bounds', () => {
      useInvestigationsStore.setState({
        nodes: [],
        drawings: [
          makeDrawing({
            record_id: 'draw-1',
            points: [{ x: 50, y: 50 }, { x: 100, y: 100 }],
          }),
          makeDrawing({
            record_id: 'draw-2',
            points: [{ x: 300, y: 300 }, { x: 400, y: 400 }],
          }),
        ],
      });

      const { selectByMarquee } = useInvestigationsStore.getState();
      selectByMarquee({ x1: 0, y1: 0, x2: 150, y2: 150 });

      const selected = useInvestigationsStore.getState().selectedDrawingIds;
      expect(selected).toContain('draw-1');
      expect(selected).not.toContain('draw-2');
    });

    it('should skip drawings with no points', () => {
      useInvestigationsStore.setState({
        nodes: [],
        drawings: [
          makeDrawing({
            record_id: 'draw-1',
            points: [],
          }),
        ],
      });

      const { selectByMarquee } = useInvestigationsStore.getState();
      selectByMarquee({ x1: 0, y1: 0, x2: 150, y2: 150 });

      expect(useInvestigationsStore.getState().selectedDrawingIds.size).toBe(0);
    });
  });
});
