import { toast } from '@/store/toastStore';
import type { DeletedInvestigationRecords } from '../types';

const records = (count: number, what: string) => `${count} ${count === 1 ? 'record' : 'records'} made from it ${count === 1 ? 'was' : 'were'} ${what}.`;

/** Says what became of the records made from a deleted investigation (those the user can see). */
export function announceDeletedInvestigation({ records_deleted: deleted, records_kept: kept }: DeletedInvestigationRecords): void {
  const parts = [...(deleted > 0 ? [records(deleted, 'deleted')] : []), ...(kept > 0 ? [records(kept, 'kept')] : [])];
  toast.success('Investigation deleted', parts.length > 0 ? parts.join(' ') : undefined);
}
