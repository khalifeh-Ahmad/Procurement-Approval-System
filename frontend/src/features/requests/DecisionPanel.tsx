import type { EmployeeDecision } from '@/lib/api/types';
import { formatDateTime } from '@/lib/labels';

/**
 * The Manager's decision. The note is shown in full, as plain text, exactly as returned:
 * it is written for the requester to read (contract §5.1), not an internal note.
 */
export function DecisionPanel({ decision }: { decision: EmployeeDecision }) {
  const approved = decision.outcome === 'APPROVED';

  return (
    <section className={`card decision ${approved ? 'decision-approved' : 'decision-rejected'}`} aria-labelledby="decision-heading">
      <h2 id="decision-heading">{approved ? 'Approved' : 'Rejected'}</h2>
      <p className="muted">
        Decided <time dateTime={decision.decided_at}>{formatDateTime(decision.decided_at)}</time>
      </p>
      {decision.note !== null ? (
        <>
          <h3>{approved ? 'Manager’s comment' : 'Reason'}</h3>
          <p className="note" data-testid="decision-note">
            {decision.note}
          </p>
        </>
      ) : (
        <p className="muted">No comment was given.</p>
      )}
    </section>
  );
}
