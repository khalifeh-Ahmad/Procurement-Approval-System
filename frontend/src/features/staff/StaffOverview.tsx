'use client';

import Link from 'next/link';
import { useEffect, useState, type ReactNode } from 'react';
import { ProblemNotice } from '@/components/ProblemNotice';
import { api } from '@/lib/api/endpoints';
import type { Overview, OverviewActionItem } from '@/lib/api/types';
import { STATUS_LABELS } from '@/lib/labels';
import { CountUp } from './CountUp';
import { OverviewChart } from './OverviewChart';
import { daysSince, formatDay, formatDays, groupThousands } from './overviewFormat';

type StaffRole = 'PROCUREMENT' | 'MANAGER';

// Both roles get the same figures; only the waiting requests, and where they are listed, differ.
const VIEWS = {
  PROCUREMENT: {
    title: 'Procurement Overview',
    requests: '/procurement/requests',
    waiting: '/procurement/requests?status=SUBMITTED',
    all: '/procurement/requests?status=ALL',
  },
  MANAGER: {
    title: 'Approvals Overview',
    requests: '/manager/requests',
    waiting: '/manager/requests', // starts on "awaiting my decision"
    all: '/manager/requests?status=ALL&assigned=ALL',
  },
} satisfies Record<StaffRole, Record<string, string>>;

const MIX = ['SUBMITTED', 'PENDING_APPROVAL', 'APPROVED', 'REJECTED'] as const;

type LoadState =
  | { status: 'loading' }
  | { status: 'error'; error: unknown }
  | { status: 'ready'; overview: Overview; loadedAt: number };

/** The staff start screen: what waits for the caller, and how requests are moving (contract §2.6). */
export function StaffOverview({ role }: { role: StaffRole }) {
  const [state, setState] = useState<LoadState>({ status: 'loading' });
  const [attempt, setAttempt] = useState(0);

  useEffect(() => {
    let active = true;

    api
      .getOverview()
      .then((overview) => active && setState({ status: 'ready', overview, loadedAt: Date.now() }))
      .catch((error: unknown) => active && setState({ status: 'error', error }));

    return () => {
      active = false;
    };
  }, [attempt]);

  if (state.status === 'loading') {
    return (
      <p className="page-status" role="status">
        Loading overview…
      </p>
    );
  }

  if (state.status === 'error') {
    return (
      <ProblemNotice error={state.error}>
        <button
          type="button"
          className="button button-secondary"
          onClick={() => {
            setState({ status: 'loading' });
            setAttempt((n) => n + 1);
          }}
        >
          Try again
        </button>
      </ProblemNotice>
    );
  }

  const { overview, loadedAt } = state;
  const view = VIEWS[role];
  const thisMonth = overview.monthly[overview.monthly.length - 1];

  return (
    <div>
      <div className="overview-head">
        <h1>{view.title}</h1>
        <dl className="figures">
          <Figure label="Waiting for you" value={overview.needs_action.total} icon={<path d="M12 7v5l3 2M21 12a9 9 0 1 1-18 0 9 9 0 0 1 18 0Z" />} />
          <Figure
            label="With Managers"
            value={overview.status_counts.PENDING_APPROVAL}
            icon={<path d="M16 8a4 4 0 1 1-8 0 4 4 0 0 1 8 0ZM4.5 20.5c.9-3.6 3.8-5.5 7.5-5.5s6.6 1.9 7.5 5.5" />}
          >
            {overview.unassigned_pending > 0 && <span className="chip-danger">{overview.unassigned_pending} without a Manager</span>}
          </Figure>
          <Figure
            label="Decided this month"
            value={thisMonth.approved + thisMonth.rejected}
            icon={<path d="m8 12.2 2.8 2.8L16 9.5M21 12a9 9 0 1 1-18 0 9 9 0 0 1 18 0Z" />}
          />
        </dl>
      </div>

      <div className="overview-grid">
        <NeedsAction role={role} needsAction={overview.needs_action} now={loadedAt} />
        <OverviewChart monthly={overview.monthly} />
        <ApprovedValue totals={overview.approved_value} />
        <StatusMix counts={overview.status_counts} allHref={view.all} />
      </div>
    </div>
  );
}

function Figure({ label, value, icon, children }: { label: string; value: number; icon: ReactNode; children?: ReactNode }) {
  return (
    <div className="figure">
      <dt>
        <span className="figure-icon" aria-hidden="true">
          <svg viewBox="0 0 24 24">{icon}</svg>
        </span>
        {label}
      </dt>
      <dd>
        <span className="figure-value">
          <CountUp value={value} />
        </span>
        {children}
      </dd>
    </div>
  );
}

function OpenLink({ href, label }: { href: string; label: string }) {
  return (
    <Link href={href} className="open-link" aria-label={label}>
      <svg viewBox="0 0 24 24" aria-hidden="true">
        <path d="M7.5 16.5 16.5 7.5M9 7.5h7.5V15" />
      </svg>
    </Link>
  );
}

function NeedsAction({ role, needsAction, now }: { role: StaffRole; needsAction: Overview['needs_action']; now: number }) {
  const view = VIEWS[role];
  const { total, items } = needsAction;
  const viewWaiting = total === 1 ? 'View 1 waiting request' : `View all ${total} waiting requests`;

  return (
    <section className="card overview-actions" aria-labelledby="needs-action-heading">
      <div className="panel-head">
        <h2 id="needs-action-heading">Needs your action</h2>
        {total > 0 && (
          <>
            <span className="muted">{total}</span>
            <OpenLink href={view.waiting} label={viewWaiting} />
          </>
        )}
      </div>

      {total === 0 ? (
        <div className="panel-empty">
          <p>Nothing is waiting for you.</p>
          <Link href={view.all}>View all requests</Link>
        </div>
      ) : (
        <ul className="action-cards">
          {items.map((item) => (
            <li key={item.id}>
              <ActionCard role={role} item={item} href={`${view.requests}/${item.id}`} now={now} />
            </li>
          ))}
        </ul>
      )}

      {total > items.length && (
        <p className="action-more">
          <Link href={view.waiting}>{viewWaiting}</Link>
        </p>
      )}
    </section>
  );
}

function ActionCard({ role, item, href, now }: { role: StaffRole; item: OverviewActionItem; href: string; now: number }) {
  const days = daysSince(item.waiting_since, now);

  return (
    <Link href={href} className="action-card">
      <p className={`action-since dot-${item.status.toLowerCase()}`}>
        {role === 'PROCUREMENT' ? 'Submitted' : item.approval_level === 2 ? 'First approved' : 'Forwarded'} {formatDay(item.waiting_since)}
      </p>
      <p className="action-title">{item.title || <em className="muted">Untitled</em>}</p>
      <p className="muted action-owner">{item.owner.name}</p>
      {role === 'MANAGER' ? (
        <>
          <p className="action-figure">
            {item.selected_amount !== null && groupThousands(item.selected_amount)} {item.currency}
          </p>
          <p className="muted action-note">{days === 0 ? 'Today' : `Waiting ${formatDays(days)}`}</p>
        </>
      ) : (
        <>
          <p className="action-figure">{days === 0 ? 'Today' : formatDays(days)}</p>
          <p className="muted action-note">
            waiting{item.currency && ` · ${item.currency}`}
          </p>
        </>
      )}
    </Link>
  );
}

/** One row per currency: amounts in different currencies are never added together. */
function ApprovedValue({ totals }: { totals: Overview['approved_value'] }) {
  return (
    <section className="card overview-value" aria-labelledby="approved-value-heading">
      <div className="panel-head">
        <h2 id="approved-value-heading">Approved value</h2>
      </div>
      {totals.length === 0 ? (
        <p className="muted">Nothing approved yet.</p>
      ) : (
        <>
          <dl className="value-rows">
            {totals.map(({ currency, total_amount }) => (
              <div key={currency}>
                <dt>{currency}</dt>
                <dd>{groupThousands(total_amount)}</dd>
              </div>
            ))}
          </dl>
          <p className="muted caption">All time</p>
        </>
      )}
    </section>
  );
}

function StatusMix({ counts, allHref }: { counts: Overview['status_counts']; allHref: string }) {
  const total = MIX.reduce((sum, status) => sum + counts[status], 0);

  return (
    <section className="card overview-mix" aria-labelledby="status-mix-heading">
      <div className="panel-head">
        <h2 id="status-mix-heading">Status mix</h2>
        <OpenLink href={allHref} label="View all requests" />
      </div>

      {total === 0 ? (
        <p className="muted">No submitted requests yet.</p>
      ) : (
        <p className="hero">
          <strong>
            <CountUp value={total} />
          </strong>{' '}
          {total === 1 ? 'request' : 'requests'}
        </p>
      )}

      <div className={total === 0 ? 'mix mix-none' : 'mix'} aria-hidden="true">
        {MIX.filter((status) => counts[status] > 0).map((status) => (
          <span key={status} className={`mix-${status.toLowerCase()}`} style={{ flexGrow: counts[status] }} />
        ))}
      </div>

      <ul className="mix-rows">
        {MIX.map((status) => (
          <li key={status} className={`dot-${status.toLowerCase()}`}>
            <span className="mix-label">{STATUS_LABELS[status]}</span> <span className="mix-count">{counts[status]}</span>{' '}
            <span className="muted mix-percent">{total === 0 ? 0 : Math.round((counts[status] / total) * 100)}%</span>
          </li>
        ))}
      </ul>
    </section>
  );
}
