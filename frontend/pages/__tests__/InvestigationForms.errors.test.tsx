import { describe, it, expect, vi, beforeEach } from 'vitest';
import { AxiosError, AxiosHeaders, type AxiosResponse, type InternalAxiosRequestConfig } from 'axios';
import { render, screen, fireEvent, waitFor } from '@/test/test-utils';
import { InvestigationFormModal } from '../components/InvestigationFormModal';
import { InvestigationsPage } from '../InvestigationsPage';
import { useInvestigationsStore } from '@/modules/investigations/store';
import * as investigationsApi from '@/modules/investigations/api';
import { toast } from '@/store/toastStore';
import { makeInvestigation, makeInvestigationStatistics } from '../../__tests__/fixtures';

// the real store, with its API mocked
vi.mock('@/modules/investigations/api', () => ({
  listInvestigations: vi.fn(),
  searchInvestigations: vi.fn(),
  getInvestigationStats: vi.fn(),
  createInvestigation: vi.fn(),
  updateInvestigation: vi.fn(),
  deleteInvestigation: vi.fn(),
  exportInvestigations: vi.fn(),
}));

vi.mock('@/modules/folders/api', () => ({
  addItemToFolder: vi.fn(),
}));

vi.mock('@/store/toastStore', () => ({
  toast: { success: vi.fn(), error: vi.fn(), warning: vi.fn(), info: vi.fn() },
}));

const apiError = (status: number, data: unknown) => {
  const config: InternalAxiosRequestConfig = { headers: new AxiosHeaders() };
  const response: AxiosResponse = { status, statusText: '', headers: {}, config, data };
  return new AxiosError(`Request failed with status code ${status}`, 'ERR_BAD_REQUEST', config, {}, response);
};

const stored = makeInvestigation({
  description: 'Harbour fraud ring',
  case_number: 'CASE-2026-001',
  start_date: '2026-01-05',
  end_date: '2026-02-01',
  tags: '["urgent"]',
});

const field = (name: string) => {
  const element = document.querySelector(`[name="${name}"]`);
  if (!(element instanceof HTMLInputElement || element instanceof HTMLTextAreaElement)) {
    throw new Error(`expected the ${name} field`);
  }
  return element;
};

describe('InvestigationFormModal edit', () => {
  beforeEach(() => {
    vi.clearAllMocks();
    useInvestigationsStore.setState({ investigations: [stored], isSaving: false, error: null });
    vi.mocked(investigationsApi.updateInvestigation).mockResolvedValue(stored);
  });

  // `x || undefined` left every cleared field out of the PUT (axios drops undefined) and the
  // API keeps a field it is not sent: the old description, case number and dates came back.
  it('sends null for the fields the user cleared', async () => {
    const onSave = vi.fn(() => Promise.resolve());
    render(<InvestigationFormModal investigation={stored} onClose={vi.fn()} onSave={onSave} />);

    fireEvent.change(field('description'), { target: { value: '' } });
    fireEvent.change(field('case_number'), { target: { value: '' } });
    fireEvent.change(field('start_date'), { target: { value: '' } });
    fireEvent.change(field('end_date'), { target: { value: '' } });
    const removeTag = screen.getByText('urgent').querySelector('button');
    if (!removeTag) throw new Error('expected the remove-tag button');
    fireEvent.click(removeTag);
    fireEvent.click(screen.getByRole('button', { name: 'Update Investigation' }));

    await waitFor(() => expect(onSave).toHaveBeenCalled());
    expect(investigationsApi.updateInvestigation).toHaveBeenCalledWith(
      'inv-1',
      expect.objectContaining({ description: null, case_number: null, start_date: null, end_date: null, tags: null }),
    );
  });

  // The toast said only "Failed to save investigation. Please try again."
  it("says why the save failed and stays open", async () => {
    vi.mocked(investigationsApi.updateInvestigation).mockRejectedValue(
      apiError(403, { value: false, result: 'Permission denied' }),
    );
    const onSave = vi.fn(() => Promise.resolve());
    render(<InvestigationFormModal investigation={stored} onClose={vi.fn()} onSave={onSave} />);

    fireEvent.click(screen.getByRole('button', { name: 'Update Investigation' }));

    await waitFor(() => expect(toast.error).toHaveBeenCalledWith('Failed to save investigation', 'Permission denied'));
    expect(onSave).not.toHaveBeenCalled();
    expect(screen.getByRole('heading', { name: 'Edit Investigation' })).toBeInTheDocument();
  });
});

describe('InvestigationsPage load failure', () => {
  beforeEach(() => {
    vi.clearAllMocks();
    useInvestigationsStore.setState({ investigations: [], listLoading: false, error: null });
    vi.mocked(investigationsApi.getInvestigationStats).mockResolvedValue(makeInvestigationStatistics());
  });

  // The store reports a failed load only as `error`, which the list page does not render: the
  // page looked empty.
  it('says the list could not be loaded', async () => {
    vi.mocked(investigationsApi.listInvestigations).mockRejectedValue(
      apiError(500, { value: false, result: 'Database unavailable' }),
    );
    render(<InvestigationsPage />);

    await waitFor(() => expect(toast.error).toHaveBeenCalledWith('Error', 'Database unavailable'));
  });
});
