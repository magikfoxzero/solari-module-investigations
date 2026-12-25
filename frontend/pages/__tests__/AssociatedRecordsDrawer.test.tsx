/**
 * AssociatedRecordsDrawer: deleting a record says whether its nodes went with it. The store puts a node
 * back that the server keeps, and does not throw: once a record is gone, only the investigation's owner
 * or an administrator may take its node off.
 */
import { describe, it, expect, vi, beforeEach } from 'vitest';
import { render, screen, fireEvent, waitFor } from '@testing-library/react';
import { useInvestigationsStore } from '@/modules/investigations/store';
import { deleteNote } from '@/modules/notes/api';
import { toast } from '@/store/toastStore';
import { AssociatedRecordsDrawer } from '../components/AssociatedRecordsDrawer';

vi.mock('@/modules/investigations/store', async () => {
  const { create } = await import('zustand');
  return { useInvestigationsStore: create<Record<string, unknown>>(() => ({})) };
});
vi.mock('@/modules/notes/api', async (original) => ({ ...(await original<object>()), deleteNote: vi.fn(() => Promise.resolve()) }));
vi.mock('@/store/toastStore', () => ({ toast: { success: vi.fn(), warning: vi.fn(), error: vi.fn() } }));
vi.mock('../components/EntityModalDispatcher', () => ({ EntityModalDispatcher: () => null }));
vi.mock('../components/EntityPreview', () => ({ EntityPreview: () => null }));

const node = (id: string, entity: string) => ({ record_id: id, entity_type: 'note', entity_id: entity, display_label: `Note ${id}`, x: 0, y: 0 });

/** Delete the record of the first node; the server keeps the nodes named in `keeps`. */
async function deleteFirst(keeps: string[]) {
  useInvestigationsStore.setState({
    nodes: [node('n1', 'note-1'), node('n2', 'note-1'), node('n3', 'note-2')],
    deleteNode: vi.fn((id: string) => {
      if (!keeps.includes(id)) {
        useInvestigationsStore.setState((s) => ({ nodes: s.nodes.filter((n) => n.record_id !== id) }));
      }
      return Promise.resolve();
    }),
  } as never, true);
  render(<AssociatedRecordsDrawer isOpen onClose={vi.fn()} />);
  fireEvent.click(screen.getAllByTitle('Delete entity')[0]!);
  fireEvent.click(screen.getByRole('button', { name: /^(delete|continue|yes)/i }));
  fireEvent.change(screen.getByPlaceholderText('Type DELETE'), { target: { value: 'DELETE' } });
  const buttons = screen.getAllByRole('button').filter((b) => /delete/i.test(b.textContent ?? '') && !b.hasAttribute('disabled'));
  fireEvent.click(buttons[buttons.length - 1]!);
  await waitFor(() => expect(deleteNote).toHaveBeenCalledWith('note-1'));
  await waitFor(() => expect(vi.mocked(toast.success).mock.calls.length + vi.mocked(toast.warning).mock.calls.length).toBe(1));
}

describe('AssociatedRecordsDrawer', () => {
  beforeEach(() => vi.clearAllMocks());

  it('says so when every node of the record went with it', async () => {
    await deleteFirst([]);
    expect(toast.success).toHaveBeenCalledWith('Entity deleted and removed from 2 canvas locations');
    expect(useInvestigationsStore.getState().nodes.map((n) => n.record_id)).toEqual(['n3']);
  });

  it.each([[['n2'], 1], [['n1', 'n2'], 2]])('counts the nodes the server kept (%j)', async (keeps, count) => {
    await deleteFirst(keeps);
    expect(toast.success).not.toHaveBeenCalled();
    expect(toast.warning).toHaveBeenCalledWith(
      `Entity deleted, but ${count} canvas node(s) could not be removed. The investigation's owner can remove them.`,
    );
  });
});
