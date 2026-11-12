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

type ListState =
  | { status: 'loading' }
  | { status: 'error'; error: unknown }
  | { status: 'ready'; rows: StaffRequestSummary[]; meta: PageMeta };

// Staff never see drafts (the API leaves them out), so there is nothing to filter by.
const FILTERS = STATUSES.filter((status) => status !== 'DRAFT');

// In the URL, "every status" / "every Manager" on a list that has a default filter.
const ALL = 'ALL';

const ASSIGNED_LABELS: Record<AssignedFilter, string> = { me: 'Assigned to me', none: 'No Manager assigned' };

const isAssigned = (value: string | null): value is AssignedFilter => value === 'me' || value === 'none';

/**
 * Every submitted (non-draft) request, newest first, with who asked for it and its Manager.
 * `defaultStatus` / `defaultAssigned` are the filters used when the URL names none (the Manager starts
 * on the requests assigned to them and awaiting a decision). `assignedFilters` are the Manager filters
 * this role may use; the API refuses the others.
 */
export function StaffRequestList({
  basePath,
  defaultStatus,
  assignedFilters = [],
  defaultAssigned,
}: {
  basePath: string;
  defaultStatus?: RequestStatus;
  assignedFilters?: AssignedFilter[];
  defaultAssigned?: AssignedFilter;
}) {
  const router = useRouter();
  const pathname = usePathname();
  const searchParams = useSearchParams();

  const rawStatus = searchParams.get('status');
  const status = isStatus(rawStatus) ? rawStatus : rawStatus === ALL ? undefined : defaultStatus;
  const rawAssigned = searchParams.get('assigned');
  const assigned =
    isAssigned(rawAssigned) && assignedFilters.includes(rawAssigned)
      ? rawAssigned
      : rawAssigned === ALL
        ? undefined
        : defaultAssigned;
  const page = Math.max(1, Number.parseInt(searchParams.get('page') ?? '1', 10) || 1);

  const [state, setState] = useState<ListState>({ status: 'loading' });
  const [attempt, setAttempt] = useState(0);

  useEffect(() => {
    let active = true;

    api
      .listStaffRequests(assigned ? { status, assigned_to: assigned, page } : { status, page })
      .then((result) => active && setState({ status: 'ready', rows: result.data, meta: result.meta }))
      .catch((error: unknown) => active && setState({ status: 'error', error }));

    return () => {
      active = false;
    };
  }, [status, assigned, page, attempt]);

  function go(next: { status?: string; assigned?: string; page?: number }) {
    const params = new URLSearchParams();
    if (next.status) params.set('status', next.status);
    else if (defaultStatus) params.set('status', ALL);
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
          onChange={(e) => go({ status: e.target.value || undefined, assigned })}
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
                  {ASSIGNED_LABELS[value]}
                </option>
              ))}
            </select>
          </>
        )}
      </div>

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
            {assigned === 'me'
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
                    {row.status !== 'SUBMITTED' && ` · Manager: ${row.assigned_manager?.name ?? 'not assigned'}`} · updated{' '}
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
