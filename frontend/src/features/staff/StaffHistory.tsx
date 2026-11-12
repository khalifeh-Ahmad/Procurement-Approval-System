import type { StaffHistoryEntry } from '@/lib/api/types';
import { EVENT_LABELS, ROLE_LABELS, formatDateTime } from '@/lib/labels';

/** Staff history, oldest first: actor names are staff-visible (the Employee sees roles only). */
export function StaffHistory({ entries }: { entries: StaffHistoryEntry[] }) {
  return (
    <section className="card" aria-labelledby="history-heading">
      <h2 id="history-heading">History</h2>
      <ol className="history">
        {entries.map((entry, index) => (
          <li key={index} className="history-entry">
            <p className="history-event">{EVENT_LABELS[entry.event]}</p>
            <p className="muted">
              by {entry.actor.name} ({ROLE_LABELS[entry.actor.role]}) ·{' '}
              <time dateTime={entry.occurred_at}>{formatDateTime(entry.occurred_at)}</time>
            </p>
            {entry.assignment && (
              <p>
                {entry.assignment.previous_manager
                  ? `${entry.assignment.previous_manager.name} → ${entry.assignment.assigned_manager.name}`
                  : `Assigned to ${entry.assignment.assigned_manager.name}`}
              </p>
            )}
            {entry.assignment && <p className="note">Reason: {entry.assignment.reason}</p>}
            {/* Plain text, never HTML. */}
            {entry.note !== null && <p className="note">{entry.note}</p>}
          </li>
        ))}
      </ol>
    </section>
  );
}
