import { describe, it, expect, vi, beforeEach } from 'vitest';
import { render, screen, fireEvent, waitFor } from '@/test/test-utils';
import { InvestigationFormModal } from '../components/InvestigationFormModal';
import { useInvestigationsStore } from '@/modules/investigations/store';
import * as investigationsApi from '@/modules/investigations/api';
import { makeInvestigation } from '../../__tests__/fixtures';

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

// The statuses the API stores: InvestigationsPlugin::getValidationRules() 'status' (in:...)
const API_STATUSES = ['open', 'in_progress', 'on_hold', 'closed', 'archived'];

const stored = makeInvestigation({ status: 'open' });

const statusSelect = () => {
  const element = document.querySelector('select[name="status"]');
  if (!(element instanceof HTMLSelectElement)) throw new Error('expected the status select');
  return element;
};

describe('InvestigationFormModal status', () => {
  beforeEach(() => {
    vi.clearAllMocks();
    useInvestigationsStore.setState({ investigations: [stored], isSaving: false, error: null });
    vi.mocked(investigationsApi.updateInvestigation).mockResolvedValue(stored);
  });

  // The form offered "Active" ('active'), which the API refuses with a 422, and no In Progress.
  it('offers exactly the statuses the API stores', () => {
    render(<InvestigationFormModal investigation={stored} onClose={vi.fn()} onSave={vi.fn(() => Promise.resolve())} />);

    expect(Array.from(statusSelect().options).map((o) => o.value)).toEqual(API_STATUSES);
  });

  it('sends in_progress for In Progress', async () => {
    const onSave = vi.fn(() => Promise.resolve());
    render(<InvestigationFormModal investigation={stored} onClose={vi.fn()} onSave={onSave} />);

    fireEvent.change(statusSelect(), { target: { value: 'in_progress' } });
    expect(statusSelect().selectedOptions[0]?.textContent).toBe('In Progress');
    fireEvent.click(screen.getByRole('button', { name: 'Update Investigation' }));

    await waitFor(() => expect(onSave).toHaveBeenCalled());
    expect(investigationsApi.updateInvestigation).toHaveBeenCalledWith(
      'inv-1',
      expect.objectContaining({ status: 'in_progress' }),
    );
  });
});
