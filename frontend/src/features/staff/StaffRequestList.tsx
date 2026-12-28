'use client';

import Link from 'next/link';
import { useEffect, useState } from 'react';
import { usePathname, useRouter, useSearchParams } from 'next/navigation';
import { Pager } from '@/components/Pager';
import { ProblemNotice } from '@/components/ProblemNotice';
import { StatusBadge } from '@/components/StatusBadge';
import { api, type AssignedFilter } from '@/lib/api/endpoints';
import type { PageMeta, RequestStatus, StaffRequestSummary } from '@/lib/api/types';
import { STATUS_LABELS, STATUSES, formatDateTime, isStatus } from '@/lib/labels';
import { currentApprover } from './approval';

type ListState =
  | { status: 'loading' }
  | { status: 'error'; error: unknown }
  | { status: 'ready'; rows: StaffRequestSummary[]; meta: PageMeta };

// Staff never see drafts (the API leaves them out), so there is nothing to filter by.
const FILTERS = STATUSES.filter((status) => status !== 'DRAFT');

// In the URL, "every status" / "every Manager" on a list that has a default filter.
const ALL = 'ALL';

/**
 * `actionable`: awaiting the caller's decision now, at either level (always PENDING_APPROVAL).
 * `approver`: assigned to the caller at either level, in any status. `me` is level 1 only.
 */
type ManagerFilter = AssignedFilter | 'actionable' | 'approver';

const MANAGER_FILTER_LABELS: Record<ManagerFilter, string> = {
  actionable: 'Awaiting my decision',
  approver: 'Assigned to me (any level)',
  me: 'Assigned to me',
  none: 'No Manager assigned',
};

/**
 * Every submitted (non-draft) request, newest first, with who asked for it and its Manager.
 * `assignedFilters` are the Manager filters this role may use; the API refuses the others. A list that
 * offers `actionable` starts on it. `defaultStatus` / `defaultAssigned` are used when the URL names only
 * the other filter.
 */
export function StaffRequestList({
  basePath,
  defaultStatus,
  assignedFilters = [],
  defaultAssigned,
}: {
  basePath: string;
  defaultStatus?: RequestStatus;
  assignedFilters?: ManagerFilter[];
  defaultAssigned?: AssignedFilter;
}) {
  const router = useRouter();
  const pathname = usePathname();
  const searchParams = useSearchParams();

  const rawStatus = searchParams.get('status');
  const rawAssigned = searchParams.get('assigned');
  const namesStatus = isStatus(rawStatus) || rawStatus === ALL;
  const assigned =
    assignedFilters.find((filter) => filter === rawAssigned) ??
    (rawAssigned === ALL
      ? undefined
      : !namesStatus && assignedFilters.includes('actionable')
        ? 'actionable'
        : defaultAssigned);
  const status =
    assigned === 'actionable'
      ? 'PENDING_APPROVAL'
      : isStatus(rawStatus)
        ? rawStatus
        : rawStatus === ALL
          ? undefined
          : defaultStatus;
  const page = Math.max(1, Number.parseInt(searchParams.get('page') ?? '1', 10) || 1);

  const [state, setState] = useState<ListState>({ status: 'loading' });
  const [attempt, setAttempt] = useState(0);

  useEffect(() => {
    let active = true;

    api
      .listStaffRequests(
        assigned === 'actionable'
          ? { actionable_for: 'me', page }
          : assigned === 'approver'
            ? { status, approver: 'me', page }
            : assigned
              ? { status, assigned_to: assigned, page }
              : { status, page },
      )
      .then((result) => active && setState({ status: 'ready', rows: result.data, meta: result.meta }))
      .catch((error: unknown) => active && setState({ status: 'error', error }));

    return () => {
      active = false;
    };
  }, [status, assigned, page, attempt]);

  function go(next: { status?: string; assigned?: string; page?: number }) {
    const params = new URLSearchParams();
    // "Awaiting my decision" is always "Pending approval": the URL does not repeat it.
    if (next.assigned !== 'actionable') {
      if (next.status) params.set('status', next.status);
      else if (defaultStatus) params.set('status', ALL);
    }
    if (next.assigned) params.set('assigned', next.assigned);
    else if (defaultAssigned) params.set('assigned', ALL);
    if (next.page && next.page > 1) params.set('page', String(next.page));
    const query = params.toString();
    setState({ status: 'loading' });
    router.push(query ? `${pathname}?${query}` : pathname);
  }

  return (
    <section>
      <div className="page-head">
        <h1>Requests</h1>
      </div>

      <div className="toolbar">
        <label htmlFor="status-filter">Status</label>
        <select
          id="status-filter"
          value={status ?? ''}
          onChange={(e) =>
            // Nothing in another status awaits a decision: show all of the Manager's own requests instead.
            go({ status: e.target.value || undefined, assigned: assigned === 'actionable' ? 'approver' : assigned })
          }
        >
          <option value="">All</option>
          {FILTERS.map((value) => (
            <option key={value} value={value}>
              {STATUS_LABELS[value]}
            </option>
          ))}
        </select>
        {assignedFilters.length > 0 && (
          <>
            <label htmlFor="assigned-filter">Manager</label>
            <select
              id="assigned-filter"
              value={assigned ?? ''}
              onChange={(e) => go({ status, assigned: e.target.value || undefined })}
            >
              <option value="">Any Manager</option>
              {assignedFilters.map((value) => (
                <option key={value} value={value}>
                  {MANAGER_FILTER_LABELS[value]}
                </option>
              ))}
            </select>
          </>
        )}
      </div>

      {/* assigned_to=me is the first (or only) approval: say where the others are (contract §2.1.1). */}
      {assigned === 'me' && (
        <p className="muted">Requests where you give the second approval are listed under “Assigned to me (any level)”.</p>
      )}

      {state.status === 'loading' && (
        <p className="page-status" role="status">
          Loading requests…
        </p>
      )}

      {state.status === 'error' && (
        <ProblemNotice error={state.error}>
          <button type="button" className="button button-secondary" onClick={() => setAttempt((n) => n + 1)}>
            Try again
          </button>
        </ProblemNotice>
      )}

      {state.status === 'ready' && state.rows.length === 0 && (
        <div className="empty">
          <p>
            {assigned === 'actionable'
              ? 'No requests are awaiting your decision.'
              : assigned === 'me' || assigned === 'approver'
                ? status
                  ? `No requests assigned to you with status “${STATUS_LABELS[status]}”.`
                  : 'No requests are assigned to you.'
                : status
                  ? `No requests with status “${STATUS_LABELS[status]}”.`
                  : 'No submitted requests yet.'}
          </p>
        </div>
      )}

      {state.status === 'ready' && state.rows.length > 0 && (
        <>
          <ul className="request-list" aria-label="Requests">
            {state.rows.map((row) => (
              <li key={row.id}>
                <Link href={`${basePath}/${row.id}`} className="request-row">
                  <span className="request-row-title">{row.title || <em className="muted">Untitled</em>}</span>
                  <StatusBadge status={row.status} />
                  <span className="muted request-row-meta">
                    #{row.id} · {row.owner.name} · {row.currency ?? 'No currency'}
                    {row.status !== 'SUBMITTED' && ` · Manager: ${managerOf(row)}`} · updated{' '}
                    {formatDateTime(row.updated_at)}
                  </span>
                </Link>
              </li>
            ))}
          </ul>
          <Pager meta={state.meta} onPage={(next) => go({ status, assigned, page: next })} />
        </>
      )}
    </section>
  );
}

/** Whose decision is awaited, or on a decided request, who made the final one. */
function managerOf(row: StaffRequestSummary): string {
  const name = currentApprover(row)?.name ?? 'not assigned';
  if (row.approval?.levels !== 2) return name;

  return row.status === 'PENDING_APPROVAL' ? `${name}, approval ${row.approval.current_level} of 2` : `${name} (decided)`;
}
