/**
 * NodePropertiesPanel / ConnectionPropertiesPanel — clearing a text field. The panels saved
 * `e.target.value || undefined`: axios drops undefined from the PUT and the API keeps a field it
 * is not sent, so an emptied label or note came back on the next load.
 */
import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest';
import { render, screen, fireEvent, act } from '@testing-library/react';
import { useInvestigationsStore } from '@/modules/investigations/store';
import { NodePropertiesPanel } from '../components/NodePropertiesPanel';
import { ConnectionPropertiesPanel } from '../components/ConnectionPropertiesPanel';
import { makeNode, makeConnection } from '../../__tests__/fixtures';

const m = vi.hoisted(() => ({
  updateNode: vi.fn(() => Promise.resolve()),
  updateConnection: vi.fn(() => Promise.resolve()),
}));

// A real (tiny) zustand store: the panels are memo components with no props.
vi.mock('@/modules/investigations/store', async () => {
  const { create } = await import('zustand');
  return { useInvestigationsStore: create<Record<string, unknown>>(() => ({})) };
});

vi.mock('@/store/uiStore', () => ({
  confirmAction: vi.fn(() => Promise.resolve(false)),
}));

describe('clearing a text field in the properties panels', () => {
  beforeEach(() => {
    vi.clearAllMocks();
    vi.useFakeTimers();
  });

  afterEach(() => {
    vi.useRealTimers();
  });

  it('saves label_override: null and notes: null for a node', () => {
    act(() => {
      useInvestigationsStore.setState({
        selectedNodeIds: new Set(['node-1']),
        nodes: [makeNode({ label_override: 'The boss', notes: 'Seen twice' })],
        updateNode: m.updateNode,
        deleteNode: vi.fn(() => Promise.resolve()),
        clearSelection: vi.fn(),
      });
    });
    render(<NodePropertiesPanel />);

    fireEvent.change(screen.getByDisplayValue('The boss'), { target: { value: '' } });
    act(() => {
      vi.advanceTimersByTime(600);
    });
    expect(m.updateNode).toHaveBeenLastCalledWith('node-1', { label_override: null });

    fireEvent.change(screen.getByDisplayValue('Seen twice'), { target: { value: '' } });
    act(() => {
      vi.advanceTimersByTime(600);
    });
    expect(m.updateNode).toHaveBeenLastCalledWith('node-1', { notes: null });
  });

  it('saves relationship_label: null and notes: null for a connection', () => {
    act(() => {
      useInvestigationsStore.setState({
        selectedConnectionId: 'conn-1',
        nodes: [],
        connections: [makeConnection({ relationship_label: 'works with', notes: 'Since 2019' })],
        updateConnection: m.updateConnection,
        deleteConnection: vi.fn(() => Promise.resolve()),
        clearSelection: vi.fn(),
      });
    });
    render(<ConnectionPropertiesPanel />);

    fireEvent.change(screen.getByDisplayValue('works with'), { target: { value: '' } });
    act(() => {
      vi.advanceTimersByTime(600);
    });
    expect(m.updateConnection).toHaveBeenLastCalledWith('conn-1', { relationship_label: null });

    fireEvent.change(screen.getByDisplayValue('Since 2019'), { target: { value: '' } });
    act(() => {
      vi.advanceTimersByTime(600);
    });
    expect(m.updateConnection).toHaveBeenLastCalledWith('conn-1', { notes: null });
  });
});
