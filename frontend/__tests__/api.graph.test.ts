import { describe, it, expect, vi, beforeEach } from 'vitest';
import apiClient from '@/api/client';
import { applyLayout, getGraph, updateCanvasState } from '../api';

vi.mock('@/api/client', () => ({
  default: { get: vi.fn(), post: vi.fn(), put: vi.fn() },
  unwrapResponse: vi.fn((response: { data: { value: boolean; result: unknown } }) => {
    if (!response.data.value) throw new Error('API error');
    return response.data.result;
  }),
}));

// GET /api/investigations/{id}/graph as InvestigationsController::getGraph() answers it: the graph
// is the result itself (no `graph` key)
const graphResult = {
  nodes: [{ record_id: 'n1', x: 10, y: 20, width: 200, height: 100 }],
  connections: [{ record_id: 'c1', from_node_id: 'n1', to_node_id: 'n2' }],
  drawings: [],
  canvas_state: null,
  bounds: { left: 10, top: 20, right: 210, bottom: 120, width: 200, height: 100 },
  counts: { nodes: 1, connections: 1, drawings: 0 },
};

describe('investigations api', () => {
  beforeEach(() => {
    vi.clearAllMocks();
  });

  // It read `result.graph`, which the API never sends: every refetch got undefined, so loadGraph and
  // refreshGraphData (a collaborator's node / connection event) failed and the canvas never showed
  // other people's changes - nor a restored node's connections (INVEST-2, 2026-12-06)
  it('getGraph returns the graph the API answers', async () => {
    vi.mocked(apiClient.get).mockResolvedValue({ data: { value: true, result: graphResult } });

    const graph = await getGraph('inv-1');

    expect(apiClient.get).toHaveBeenCalledWith('/investigations/inv-1/graph');
    expect(graph).toEqual(graphResult);
    expect(graph.connections.map((c) => c.record_id)).toEqual(['c1']);
  });

  // The layout's options are padding and spacing; the SPA sends neither (W4-20: node_spacing and
  // animation, which it offered, were read by nothing)
  it('applyLayout sends the layout type alone', async () => {
    vi.mocked(apiClient.post).mockResolvedValue({
      data: { value: true, result: { layout: { positions: {}, layout_type: 'grid', node_count: 0 }, message: 'ok' } },
    });

    await applyLayout('inv-1', 'grid');

    expect(apiClient.post).toHaveBeenCalledWith('/investigations/inv-1/layout', { layout_type: 'grid' });
  });

  // PUT /{id}/canvas takes zoom / panX / panY as the body's own fields (as the functional suite
  // sends them). The SPA sent them inside `canvas_state`, a field the route does not read: every
  // save answered 200 and stored nothing (INVEST-2, 2026-12-06)
  it('updateCanvasState sends the state as the body itself', async () => {
    vi.mocked(apiClient.put).mockResolvedValue({
      data: { value: true, result: { canvas_state: { zoom: 4, panX: -403200, panY: 410000 }, message: 'ok' } },
    });

    const saved = await updateCanvasState('inv-1', { zoom: 4, panX: -403200, panY: 410000 });

    expect(apiClient.put).toHaveBeenCalledWith('/investigations/inv-1/canvas', { zoom: 4, panX: -403200, panY: 410000 });
    expect(saved).toEqual({ zoom: 4, panX: -403200, panY: 410000 });
  });
});
