import { useState } from 'react';
import { ConfirmDialog } from '@/components/common/ConfirmDialog';
import type { Investigation } from '../../types';

interface DeleteInvestigationDialogProps {
  investigation: Pick<Investigation, 'title'>;
  onCancel: () => void;
  /** Runs once confirmed; deleteRecords is the box, unticked unless the user ticks it. */
  onConfirm: (deleteRecords: boolean) => void;
}

/**
 * Asks before an investigation is deleted. The records made from it are kept unless the user ticks the
 * box, and then only those they could delete themselves go with it (the server decides which).
 */
export function DeleteInvestigationDialog({ investigation, onCancel, onConfirm }: DeleteInvestigationDialogProps) {
  const [deleteRecords, setDeleteRecords] = useState(false);

  return (
    <ConfirmDialog
      open={true}
      onOpenChange={(open) => {
        if (!open) onCancel();
      }}
      title="Delete Investigation"
      description={`Delete "${investigation.title}" and its canvas (nodes, connections and drawings)? You can restore it from Recently deleted. The records made from it are kept, unless you tick the box below.`}
      confirmLabel="Delete"
      variant="danger"
      onConfirm={() => onConfirm(deleteRecords)}
    >
      <label className="flex items-start gap-3 text-sm text-space-200 cursor-pointer">
        <input
          type="checkbox"
          checked={deleteRecords}
          onChange={(e) => setDeleteRecords(e.target.checked)}
          aria-describedby="delete-investigation-records-hint"
          className="mt-0.5 h-4 w-4 shrink-0"
        />
        <span>Also delete the records made from it that I am allowed to delete</span>
      </label>
      <p id="delete-investigation-records-hint" className="pl-7 text-xs text-space-400">
        This covers people, places, events, entities, notes, hypotheses, motives and inventory objects. All other kinds of
        records are always kept.
      </p>
    </ConfirmDialog>
  );
}
