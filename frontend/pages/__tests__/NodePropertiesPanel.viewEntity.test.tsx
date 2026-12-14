/**
 * NodePropertiesPanel's "View Full Entity Details" (MUT8-INV, 2026-12-08).
 *
 * Pins: a node of a linkable type opens its record's own page, /apps/<app>/<entity_id> on this
 * origin, in a new tab with window.open(url, '_blank', 'noopener,noreferrer'); a type without a
 * page (a file, or anything unknown) gets no button and opens nothing.
 *
 * The panel is imported in beforeAll, after Stryker's runner set up: its route table is a
 * module-level constant, whose mutants take effect only in a module loaded that way (README,
 * "Stryker's static mutants need a test that loads the module itself").
 */
import { describe, it, expect, vi, beforeAll, beforeEach, afterEach } from 'vitest';
import { render, screen, fireEvent, act } from '@testing-library/react';
import type { ComponentType } from 'react';
import { useInvestigationsStore } from '@/modules/investigations/store';

vi.mock('@/modules/investigations/store', async () => {
  const { create } = await import('zustand');
  return { useInvestigationsStore: create<Record<string, unknown>>(() => ({})) };
});

vi.mock('@/store/uiStore', () => ({
  confirmAction: vi.fn(() => Promise.resolve(false)),
}));

let NodePropertiesPanel: ComponentType;

beforeAll(async () => {
  ({ NodePropertiesPanel } = await import('../components/NodePropertiesPanel'));
});

function select(entityType: string, entityId: string) {
  act(() => {
    useInvestigationsStore.setState({
      selectedNodeIds: new Set(['n1']),
      nodes: [{
        record_id: 'n1', entity_type: entityType, entity_id: entityId, x: 0, y: 0, width: 200, height: 80,
        label_override: null, notes: null, display_label: 'A record', tags: [],
      }],
      updateNode: vi.fn(() => Promise.resolve()),
      deleteNode: vi.fn(() => Promise.resolve()),
      clearSelection: vi.fn(),
    } as never, true);
  });
}

describe('NodePropertiesPanel view entity', () => {
  let open: ReturnType<typeof vi.spyOn>;

  beforeEach(() => {
    vi.clearAllMocks();
    open = vi.spyOn(window, 'open').mockReturnValue(null);
  });
  afterEach(() => {
    open.mockRestore();
  });

  it.each([
    ['person', '/apps/people'],
    ['entity', '/apps/entities'],
    ['event', '/apps/events'],
    ['note', '/apps/notes'],
    ['task', '/apps/tasks'],
    ['place', '/apps/places'],
    ['inventory_object', '/apps/inventory'],
    ['hypothesis', '/apps/hypotheses'],
    ['motive', '/apps/motives'],
    ['blocknote', '/apps/blocknotes'],
  ])('opens a %s node at %s/<entity_id> in a new tab with no opener', (entityType, route) => {
    select(entityType, 'rec-42');
    render(<NodePropertiesPanel />);

    fireEvent.click(screen.getByText('View Full Entity Details'));

    expect(open).toHaveBeenCalledTimes(1);
    expect(open).toHaveBeenCalledWith(`${route}/rec-42`, '_blank', 'noopener,noreferrer');
  });

  it.each(['file', 'tag', 'unknown'])('offers no page for a %s node', (entityType) => {
    select(entityType, 'rec-42');
    render(<NodePropertiesPanel />);

    expect(screen.getByText('A record')).toBeInTheDocument();
    expect(screen.queryByText('View Full Entity Details')).not.toBeInTheDocument();
    expect(open).not.toHaveBeenCalled();
  });
});
