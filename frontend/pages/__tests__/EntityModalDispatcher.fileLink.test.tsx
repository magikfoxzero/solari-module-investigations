/**
 * EntityModalDispatcher's file node (MUT8-INV, 2026-12-08).
 *
 * Pins: a file has no edit form; its node offers a link to the file's own page on this origin,
 * /apps/files/<entity_id>, opened in the same tab (no target), built from the node's id and
 * nothing else from the record.
 */
import { describe, it, expect, vi, beforeEach } from 'vitest';
import { render, screen } from '@testing-library/react';
import { EntityModalDispatcher } from '../components/EntityModalDispatcher';

const m = vi.hoisted(() => ({ getFile: vi.fn() }));

vi.mock('@/modules/files/api', () => ({ getFile: (...a: unknown[]) => m.getFile(...a) }));
vi.mock('@/modules/people/api', () => ({ getPerson: vi.fn() }));
vi.mock('@/modules/entities/api', () => ({ getEntity: vi.fn() }));
vi.mock('@/modules/notes/api', () => ({ getNote: vi.fn() }));
vi.mock('@/modules/tasks/api', () => ({ getTask: vi.fn() }));
vi.mock('@/modules/events/api', () => ({ getEvent: vi.fn() }));
vi.mock('@/modules/places/api', () => ({ getPlace: vi.fn() }));
vi.mock('@/modules/hypotheses/api', () => ({ getHypothesis: vi.fn() }));
vi.mock('@/modules/motives/api', () => ({ getMotive: vi.fn() }));
vi.mock('@/modules/inventory/api', () => ({ getInventoryObject: vi.fn() }));
vi.mock('@/modules/tags/api', () => ({ getTag: vi.fn() }));
vi.mock('@/pages/apps/people', () => ({ PersonFormModal: () => null }));
vi.mock('@/pages/apps/entities', () => ({ EntityFormModal: () => null }));
vi.mock('@/pages/apps/places', () => ({ PlaceFormModal: () => null }));
vi.mock('@/pages/apps/events', () => ({ EventFormModal: () => null }));
vi.mock('@/pages/apps/notes', () => ({ NoteFormModal: () => null }));
vi.mock('@/pages/apps/tasks', () => ({ TaskFormModal: () => null }));
vi.mock('@/pages/apps/hypotheses', () => ({ HypothesisFormModal: () => null }));
vi.mock('@/pages/apps/motives', () => ({ MotiveFormModal: () => null }));
vi.mock('@/pages/apps/inventory', () => ({ InventoryFormModal: () => null }));
vi.mock('@/pages/apps/tags', () => ({ TagFormModal: () => null }));

describe('EntityModalDispatcher file link', () => {
  beforeEach(() => vi.clearAllMocks());

  it('links the file page on this origin by the node id, in the same tab', async () => {
    m.getFile.mockResolvedValue({ record_id: 'file-9', original_filename: 'scan.pdf', url: 'https://elsewhere.example/x' });
    render(<EntityModalDispatcher entityType="file" entityId="file-9" onClose={vi.fn()} />);

    expect(await screen.findByText('File: scan.pdf')).toBeInTheDocument();
    const a = screen.getByText('View File').closest('a')!;
    expect(a).toHaveAttribute('href', '/apps/files/file-9');
    expect(a).not.toHaveAttribute('target');
    expect(m.getFile).toHaveBeenCalledWith('file-9');
  });
});
