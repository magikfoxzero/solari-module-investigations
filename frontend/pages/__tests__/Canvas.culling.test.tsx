/**
 * Canvas's culling (D-13, 2026-12-06): a node is drawn when its own box - its stored size, as
 * InvestigationNode draws it (200 x 80 when the size is not a number) - meets the view plus a
 * 200 px buffer. It used a fixed 200 x 100 box, so a larger node whose top-left corner was past the
 * buffer to the left or above was not drawn although part of it was in view.
 *
 * jsdom gives the svg no size, so the view is Canvas's fallback 1920 x 1080. The first render has no
 * svg element to measure and draws every node; each case renders once more at its viewport.
 */
import { describe, it, expect, vi, beforeEach } from 'vitest';
import { render, screen } from '@testing-library/react';
import { createRef } from 'react';
import { Canvas } from '../components/Canvas';
import { useInvestigationsStore } from '@/modules/investigations/store';
import type { InvestigationNode } from '@/modules/investigations/types';
import { makeNode } from '../../__tests__/fixtures';

vi.mock('@/modules/investigations/store', () => ({
  useInvestigationsStore: vi.fn(),
}));
vi.mock('../components/InvestigationNode', () => ({
  InvestigationNode: ({ node }: { node: { record_id: string } }) => <div data-testid={`node-${node.record_id}`} />,
}));
vi.mock('../components/ConnectionLine', () => ({ ConnectionLine: () => null }));
vi.mock('../components/DrawingLayer', () => ({ DrawingLayer: () => null }));
vi.mock('../components/DrawingCanvas', () => ({ DrawingCanvas: () => null }));
vi.mock('../components/SelectionMarquee', () => ({ SelectionMarquee: () => null }));

const storeAt = (viewport: { x: number; y: number }, zoom: number, nodes: InvestigationNode[]) => ({
  nodes,
  connections: [],
  drawings: [],
  viewport,
  zoom,
  currentTool: 'select',
  isPanning: false,
  connectFrom: null,
  setViewport: vi.fn(),
  setZoom: vi.fn(),
  setIsPanning: vi.fn(),
  clearSelection: vi.fn(),
  selectByMarquee: vi.fn(),
  cancelConnection: vi.fn(),
});

/** The ids of the nodes Canvas draws at this viewport and zoom. */
function drawnAt(viewport: { x: number; y: number }, zoom: number, nodes: InvestigationNode[]): string[] {
  vi.mocked(useInvestigationsStore).mockReturnValue(storeAt({ x: 0, y: 0 }, 1, nodes));
  const view = render(<Canvas containerRef={createRef<HTMLDivElement>()} />);
  vi.mocked(useInvestigationsStore).mockReturnValue(storeAt(viewport, zoom, nodes));
  view.rerender(<Canvas containerRef={createRef<HTMLDivElement>()} />);
  const ids = screen.queryAllByTestId(/^node-/).map((element) => (element.getAttribute('data-testid') ?? '').slice('node-'.length));
  view.unmount();
  return ids.sort();
}

const node = (id: string, x: number, y: number, width: number, height: number) =>
  makeNode({ record_id: id, entity_id: `person-${id}`, x, y, width, height });

describe('Canvas culling', () => {
  beforeEach(() => {
    vi.clearAllMocks();
  });

  // viewport (-5000, -5000) at zoom 1: canvas x 4800..7120 and y 4800..6280 are drawn
  const view = { x: -5000, y: -5000 };

  it('draws a large node at the left or top edge whose corner is far outside the view', () => {
    const nodes = [
      node('wide', 3000, 5000, 2000, 80), // right edge at 5000: in view
      node('tall', 5000, 3000, 200, 2000), // bottom edge at 5000: in view
      node('inside', 5500, 5500, 200, 80),
    ];

    expect(drawnAt(view, 1, nodes)).toEqual(['inside', 'tall', 'wide']);
  });

  it('does not draw a node whose own box misses the view', () => {
    const nodes = [
      node('left', 4500, 5000, 200, 80), // right edge at 4700
      node('above', 5000, 4710, 200, 80), // bottom edge at 4790
      node('right', 7121, 5000, 200, 80), // left edge past 7120
      node('below', 5000, 6281, 200, 80), // top edge past 6280
      node('at-right-edge', 7120, 5000, 200, 80),
      node('at-bottom-edge', 5000, 6280, 200, 80),
      node('reaching-in', 4600, 4720, 200, 80), // right edge 4800, bottom edge 4800
    ];

    expect(drawnAt(view, 1, nodes)).toEqual(['at-bottom-edge', 'at-right-edge', 'reaching-in']);
  });

  it('takes 200 x 80 for a size that is not a number, as the node is drawn', () => {
    const nodes = [
      node('no-width', 4650, 5000, Number.NaN, 80), // right edge at 4850
      node('no-height', 5000, 4730, 200, Number.NaN), // bottom edge at 4810
      node('no-size-out', 4500, 5000, Number.NaN, Number.NaN), // right edge at 4700
      node('no-height-out', 5000, 4715, 200, Number.NaN), // bottom edge at 4795 (at 100 high: 4815)
    ];

    expect(drawnAt(view, 1, nodes)).toEqual(['no-height', 'no-width']);
  });

  it('measures the node in canvas units at any zoom', () => {
    // viewport (-2500, -2500) at zoom 0.5: canvas x 4800..9040, y 4800..7360
    const nodes = [
      node('wide', 3000, 5000, 2000, 80),
      node('left', 4500, 5000, 200, 80),
    ];

    expect(drawnAt({ x: -2500, y: -2500 }, 0.5, nodes)).toEqual(['wide']);
  });
});
