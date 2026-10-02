import type { EmployeeHistoryEntry } from '@/lib/api/types';
import { EVENT_LABELS, ROLE_LABELS, formatDateTime } from '@/lib/labels';

/** Employee-visible audit history, oldest first, exactly as the API returns it. */
export function History({ entries }: { entries: EmployeeHistoryEntry[] }) {
  return (
    <section className="card" aria-labelledby="history-heading">
      <h2 id="history-heading">History</h2>
      <ol className="history">
        {entries.map((entry, index) => (
          <li key={index} className="history-entry">
            <p className="history-event">{EVENT_LABELS[entry.event]}</p>
            <p className="muted">
              by {ROLE_LABELS[entry.actor_role]} · <time dateTime={entry.occurred_at}>{formatDateTime(entry.occurred_at)}</time>
            </p>
            {/* Plain text, never HTML (contract §5.1). */}
            {entry.note !== null && <p className="note">{entry.note}</p>}
          </li>
        ))}
      </ol>
    </section>
  );
}
