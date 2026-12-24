/**
 * InvestigationsPage — deleting from the list.
 *
 * The store's deleteInvestigation reports a failure by returning false and setting `error`,
 * which this page does not render (and the reload right after the delete clears it again):
 * the page itself has to tell the user, as the canvas page does.
 */
import { describe, it, expect, vi, beforeEach } from 'vitest';
import { render, screen, fireEvent, waitFor } from '@testing-library/react';
import { MemoryRouter } from 'react-router-dom';
import type { Investigation } from '@/modules/investigations/types';

vi.mock('@/modules/investigations/api', () => ({
  listInvestigations: vi.fn(),
  searchInvestigations: vi.fn(),
  getInvestigationStats: vi.fn(),
  deleteInvestigation: vi.fn(),
  exportInvestigations: vi.fn(),
}));

vi.mock('@/hooks', () => ({
  useDebounce: vi.fn((value: string) => value),
  useExport: vi.fn(() => ({ exporting: false, handleExport: vi.fn() })),
}));

vi.mock('@/modules/folders/folderFilterStore', () => ({
  useFolderFilterStore: () => ({ selectedFolderId: null, selectedFolder: null }),
}));

vi.mock('@/store/toastStore', () => ({
  toast: { success: vi.fn(), error: vi.fn(), warning: vi.fn(), info: vi.fn() },
}));

import * as investigationsApi from '@/modules/investigations/api';
import { toast } from '@/store/toastStore';
import { InvestigationsPage } from '../InvestigationsPage';

const investigation = {
  record_id: 'inv-1',
  title: 'Harbour fraud',
  description: null,
  status: 'open',
  priority: 'medium',
  case_number: 'CASE-1',
  start_date: null,
  end_date: null,
  due_date: null,
  canvas_state: null,
  tags: null,
  nodes_count: 0,
  created_at: '2026-01-01T00:00:00Z',
  updated_at: '2026-01-01T00:00:00Z',
} as unknown as Investigation;

const renderPage = () =>
  render(
    <MemoryRouter>
      <InvestigationsPage />
    </MemoryRouter>
  );

describe('InvestigationsPage delete', () => {
  beforeEach(() => {
    vi.clearAllMocks();
    vi.mocked(investigationsApi.listInvestigations).mockResolvedValue({
      investigations: [investigation],
      pagination: { total: 1, per_page: 20, current_page: 1, last_page: 1, from: 1, to: 1 },
    });
    vi.mocked(investigationsApi.getInvestigationStats).mockResolvedValue({ total: 1 });
  });

  it('tells the user when the delete fails, and re-enables the button', async () => {
    vi.mocked(investigationsApi.deleteInvestigation).mockRejectedValue(new Error('Server error'));
    renderPage();

    const deleteButton = await screen.findByTitle('Delete Investigation');
    fireEvent.click(deleteButton);
    fireEvent.click(await screen.findByRole('button', { name: 'Delete' }));

    await waitFor(() => expect(investigationsApi.deleteInvestigation).toHaveBeenCalledWith('inv-1', false));
    await waitFor(() =>
      expect(toast.error).toHaveBeenCalledWith('Delete failed', expect.stringContaining('Failed to delete investigation'))
    );
    // the row is still there and its button usable again
    await waitFor(() => expect(screen.getByTitle('Delete Investigation')).not.toBeDisabled());
    expect(screen.getByText('Harbour fraud')).toBeInTheDocument();
  });

  it('says the records are kept, and keeps them unless the box is ticked', async () => {
    vi.mocked(investigationsApi.deleteInvestigation).mockResolvedValue({ records_deleted: 0, records_kept: 3 });
    renderPage();

    fireEvent.click(await screen.findByTitle('Delete Investigation'));
    expect(await screen.findByText(/The records made from it are kept, unless you tick the box below/)).toBeInTheDocument();
    expect(screen.getByRole('checkbox', { name: /Also delete the records made from it/ })).not.toBeChecked();
    expect(investigationsApi.deleteInvestigation).not.toHaveBeenCalled();
    fireEvent.click(screen.getByRole('button', { name: 'Delete' }));

    await waitFor(() => expect(investigationsApi.deleteInvestigation).toHaveBeenCalledWith('inv-1', false));
    // the list reloads after the delete, and the dialog is gone
    await waitFor(() => expect(investigationsApi.listInvestigations).toHaveBeenCalledTimes(2));
    expect(screen.queryByRole('checkbox', { name: /Also delete/ })).not.toBeInTheDocument();
    expect(toast.success).toHaveBeenCalledWith('Investigation deleted', '3 records made from it were kept.');
    expect(toast.error).not.toHaveBeenCalled();
  });

  it('sends the choice to delete the records too, asked anew each time', async () => {
    vi.mocked(investigationsApi.deleteInvestigation).mockResolvedValue({ records_deleted: 1, records_kept: 2 });
    renderPage();

    fireEvent.click(await screen.findByTitle('Delete Investigation'));
    fireEvent.click(await screen.findByRole('checkbox', { name: /Also delete/ }));
    fireEvent.click(screen.getByRole('button', { name: 'Cancel' }));
    await waitFor(() => expect(screen.queryByRole('checkbox', { name: /Also delete/ })).not.toBeInTheDocument());
    expect(investigationsApi.deleteInvestigation).not.toHaveBeenCalled();

    fireEvent.click(screen.getByTitle('Delete Investigation'));
    const box = await screen.findByRole('checkbox', { name: /Also delete/ });
    expect(box).not.toBeChecked();
    fireEvent.click(box);
    fireEvent.click(screen.getByRole('button', { name: 'Delete' }));

    await waitFor(() => expect(investigationsApi.deleteInvestigation).toHaveBeenCalledWith('inv-1', true));
    await waitFor(() => expect(toast.success).toHaveBeenCalledWith(
      'Investigation deleted', '1 record made from it was deleted. 2 records made from it were kept.',
    ));
  });
});
