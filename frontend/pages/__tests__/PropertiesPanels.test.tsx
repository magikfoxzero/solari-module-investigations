/**
 * NodePropertiesPanel / ConnectionPropertiesPanel — the text inputs follow the SELECTED item:
 * filled when an item is selected (or another one is), but not reset by updates of the same
 * item (the optimistic updates of the user's own typing, or a remote edit).
 */
import { describe, it, expect, vi, beforeEach } from 'vitest';
import { render, screen, fireEvent, act } from '@testing-library/react';
import { useInvestigationsStore } from '@/modules/investigations/store';
import { NodePropertiesPanel } from '../components/NodePropertiesPanel';
import { ConnectionPropertiesPanel } from '../components/ConnectionPropertiesPanel';

// A real (tiny) zustand store: the panels are memo components with no props, so only a store
// update re-renders them, as in the app.
vi.mock('@/modules/investigations/store', async () => {
  const { create } = await import('zustand');
  return { useInvestigationsStore: create<Record<string, unknown>>(() => ({})) };
});

vi.mock('@/store/uiStore', () => ({
  confirmAction: vi.fn(() => Promise.resolve(false)),
}));

const node = (id: string, label: string, notes: string, tags: string[] = []) => ({
  record_id: id,
  entity_type: 'person',
  entity_id: `p-${id}`,
  x: 0,
  y: 0,
  width: 200,
  height: 80,
  label_override: label,
  notes,
  display_label: `Person ${id}`,
  tags,
});

const connection = (id: string, label: string, notes: string, weight = 5) => ({
  record_id: id,
  from_node_id: 'a',
  to_node_id: 'b',
  relationship_label: label,
  notes,
  weight,
});

function nodeStore(nodes: ReturnType<typeof node>[], selected: string[]) {
  act(() => {
    useInvestigationsStore.setState({
      selectedNodeIds: new Set(selected),
      nodes,
      updateNode: vi.fn(() => Promise.resolve()),
      deleteNode: vi.fn(() => Promise.resolve()),
      clearSelection: vi.fn(),
    } as never, true);
  });
}

function connectionStore(connections: ReturnType<typeof connection>[], selected: string | null, nodes: object[] = []) {
  act(() => {
    useInvestigationsStore.setState({
      selectedConnectionId: selected,
      connections,
      nodes,
      updateConnection: vi.fn(() => Promise.resolve()),
      deleteConnection: vi.fn(() => Promise.resolve()),
      clearSelection: vi.fn(),
    } as never, true);
  });
}

describe('NodePropertiesPanel inputs', () => {
  beforeEach(() => vi.clearAllMocks());

  it('fills from the selected node, keeps typing across updates of it, refills on another node', () => {
    nodeStore([node('a', 'Alpha', 'note a'), node('b', 'Beta', 'note b')], ['a']);
    render(<NodePropertiesPanel />);

    const notesInput = () => screen.getByPlaceholderText('Notes specific to this investigation...');
    expect(screen.getByPlaceholderText('Person a')).toHaveValue('Alpha');
    expect(notesInput()).toHaveValue('note a');

    fireEvent.change(screen.getByPlaceholderText('Person a'), { target: { value: 'Alph' } });

    // the same node is updated in the store (re-rendered: its new tag shows): what the user
    // typed stays
    nodeStore([node('a', 'Changed elsewhere', 'note a', ['urgent']), node('b', 'Beta', 'note b')], ['a']);
    expect(screen.getByText('urgent')).toBeInTheDocument();
    expect(screen.getByPlaceholderText('Person a')).toHaveValue('Alph');

    // another node is selected: its values
    nodeStore([node('a', 'Changed elsewhere', 'note a'), node('b', 'Beta', 'note b')], ['b']);
    expect(screen.getByPlaceholderText('Person b')).toHaveValue('Beta');
    expect(notesInput()).toHaveValue('note b');

    // deselected, then the first node again: its current values
    nodeStore([node('a', 'Changed elsewhere', 'note a2'), node('b', 'Beta', 'note b')], []);
    expect(screen.queryByPlaceholderText('Person a')).not.toBeInTheDocument();
    nodeStore([node('a', 'Changed elsewhere', 'note a2'), node('b', 'Beta', 'note b')], ['a']);
    expect(screen.getByPlaceholderText('Person a')).toHaveValue('Changed elsewhere');
    expect(notesInput()).toHaveValue('note a2');
  });
});

describe('ConnectionPropertiesPanel inputs', () => {
  beforeEach(() => vi.clearAllMocks());

  it('fills from the selected connection, keeps typing across updates of it, refills on another', () => {
    const labelInput = () => screen.getByPlaceholderText('e.g., works with, related to');
    const notesInput = () => screen.getByPlaceholderText('Additional notes about this connection...');

    connectionStore([connection('c1', 'works with', 'n1'), connection('c2', 'knows', 'n2')], 'c1');
    render(<ConnectionPropertiesPanel />);
    expect(labelInput()).toHaveValue('works with');
    expect(notesInput()).toHaveValue('n1');

    fireEvent.change(labelInput(), { target: { value: 'works for' } });

    // the same connection is updated (re-rendered: its new weight shows): the typing stays
    connectionStore([connection('c1', 'changed elsewhere', 'n1', 7), connection('c2', 'knows', 'n2')], 'c1');
    expect(screen.getByText('Weight: 7')).toBeInTheDocument();
    expect(labelInput()).toHaveValue('works for');

    connectionStore([connection('c1', 'changed elsewhere', 'n1'), connection('c2', 'knows', 'n2')], 'c2');
    expect(labelInput()).toHaveValue('knows');
    expect(notesInput()).toHaveValue('n2');

    connectionStore([connection('c1', 'changed elsewhere', 'n1b'), connection('c2', 'knows', 'n2')], null);
    expect(screen.queryByPlaceholderText('e.g., works with, related to')).not.toBeInTheDocument();
    connectionStore([connection('c1', 'changed elsewhere', 'n1b'), connection('c2', 'knows', 'n2')], 'c1');
    expect(labelInput()).toHaveValue('changed elsewhere');
    expect(notesInput()).toHaveValue('n1b');
  });
});

describe('what is written about a record this person may not read', () => {
  beforeEach(() => vi.clearAllMocks());

  const node = (id: string, can_access?: boolean) => ({ record_id: id, entity_type: 'person', entity_id: `p-${id}`, can_access });
  const texts = () => [
    screen.getByPlaceholderText('e.g., works with, related to'),
    screen.getByPlaceholderText('Additional notes about this connection...'),
    screen.getAllByRole('slider').at(-1), // the weight; the first is the line's thickness
    ...['Neutral', 'Positive', 'Negative'].map((name) => screen.getByRole('button', { name })),
  ];

  it.each([[true, true], [undefined, true], [false, false]])('node with can_access %s: its texts can be written: %s', (access, may) => {
    act(() => {
      useInvestigationsStore.setState({ selectedNodeIds: new Set(['a']), nodes: [node('b', false), node('a', access)] } as never, true);
    });
    render(<NodePropertiesPanel />);

    expect((screen.getByPlaceholderText('Override the display name...') as HTMLInputElement).disabled).toBe(!may);
    expect((screen.getByPlaceholderText('Notes specific to this investigation...') as HTMLTextAreaElement).disabled).toBe(!may);
    expect(screen.queryAllByText('You do not have access to what is written about this entity')).toHaveLength(may ? 0 : 1);
  });

  it.each([[true, true, true], [false, true, false], [true, false, false]])('connection from %s to %s: its texts can be written: %s', (from, to, may) => {
    connectionStore([connection('c1', '', '')], 'c1', [node('other', false), node('a', from), node('b', to)]);
    render(<ConnectionPropertiesPanel />);

    expect(texts().map((input) => (input as HTMLInputElement).disabled)).toEqual(Array(6).fill(!may));
    expect(screen.queryAllByText('You do not have access to what is written about this connection')).toHaveLength(may ? 0 : 1);
    expect(screen.getByTitle('Dashed')).toBeEnabled(); // how it is drawn is anyone's who may edit
  });
});
