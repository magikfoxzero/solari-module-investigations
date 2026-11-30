import { describe, it, expect, vi, beforeEach } from 'vitest';
import apiClient from '@/api/client';
import { exportInvestigations } from '../api';

vi.mock('@/api/client', () => ({
  default: { get: vi.fn() },
  unwrapResponse: vi.fn((response: { data: { value: boolean; result: unknown } }) => {
    if (!response.data.value) throw new Error('API error');
    return response.data.result;
  }),
}));

const readText = (blob: Blob) =>
  new Promise<string>((resolve, reject) => {
    const reader = new FileReader();
    reader.onload = () => resolve(String(reader.result));
    reader.onerror = () => reject(reader.error);
    reader.readAsText(blob);
  });

const rows = [
  {
    record_id: 'inv-1',
    title: '=HYPERLINK("http://evil.example","click")',
    description: '@SUM(A1:A9), then "quoted"',
    status: 'in_progress', // a status the API stores ('active' is not one)
    priority: 'high',
    case_number: '-2+3+cmd',
    created_at: '2026-11-29T10:00:00Z',
  },
];

// The investigations export answers rows and the SPA builds the CSV. It quoted cells but never
// escaped formulas, so a title like =HYPERLINK(...) ran when the file was opened in a spreadsheet.
describe('exportInvestigations csv', () => {
  beforeEach(() => {
    vi.clearAllMocks();
    vi.mocked(apiClient.get).mockResolvedValue({
      data: { value: true, result: { investigations: rows, count: 1, limit: 1000, exported_at: 'now' } },
    });
  });

  it('neutralises formula cells and quotes per RFC 4180', async () => {
    const csv = await readText(await exportInvestigations({ format: 'csv' }));

    expect(csv.split('\n')[0]).toBe('record_id,title,description,status,priority,case_number,created_at');
    expect(csv.split('\n')[1]).toBe(
      'inv-1,"\'=HYPERLINK(""http://evil.example"",""click"")","\'@SUM(A1:A9), then ""quoted""",in_progress,high,\'-2+3+cmd,2026-11-29T10:00:00Z'
    );
  });

  it('passes the export params to the API', async () => {
    await exportInvestigations({ format: 'json', with_relations: true });

    expect(apiClient.get).toHaveBeenCalledWith('/investigations/export', {
      params: { format: 'json', with_relations: true },
    });
  });
});
