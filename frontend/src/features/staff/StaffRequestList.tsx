'use client';

import Link from 'next/link';
import { useEffect, useState } from 'react';
import { usePathname, useRouter, useSearchParams } from 'next/navigation';
import { Pager } from '@/components/Pager';
import { ProblemNotice } from '@/components/ProblemNotice';
import { StatusBadge } from '@/components/StatusBadge';
import { api } from '@/lib/api/endpoints';
import type { PageMeta, RequestStatus, StaffRequestSummary } from '@/lib/api/types';
import { STATUS_LABELS, STATUSES, formatDateTime, isStatus } from '@/lib/labels';

type ListState =
  | { status: 'loading' }
  | { status: 'error'; error: unknown }
  | { status: 'ready'; rows: StaffRequestSummary[]; meta: PageMeta };

// Staff never see drafts (the API leaves them out), so there is nothing to filter by.
const FILTERS = STATUSES.filter((status) => status !== 'DRAFT');

// In the URL, "every status" on a list that has a default filter.
const ALL = 'ALL';

/**
 * Every submitted (non-draft) request, newest first, with who asked for it. `defaultStatus`
 * is the filter used when the URL names none (the Manager starts on the requests awaiting a decision).
 */
export function StaffRequestList({ basePath, defaultStatus }: { basePath: string; defaultStatus?: RequestStatus }) {
  const router = useRouter();
  const pathname = usePathname();
  const searchParams = useSearchParams();

  const rawStatus = searchParams.get('status');
  const status = isStatus(rawStatus) ? rawStatus : rawStatus === ALL ? undefined : defaultStatus;
  const page = Math.max(1, Number.parseInt(searchParams.get('page') ?? '1', 10) || 1);

  const [state, setState] = useState<ListState>({ status: 'loading' });
  const [attempt, setAttempt] = useState(0);

  useEffect(() => {
    let active = true;

    api
      .listStaffRequests({ status, page })
      .then((result) => active && setState({ status: 'ready', rows: result.data, meta: result.meta }))
      .catch((error: unknown) => active && setState({ status: 'error', error }));

    return () => {
      active = false;
    };
  }, [status, page, attempt]);

  function go(next: { status?: string; page?: number }) {
    const params = new URLSearchParams();
    if (next.status) params.set('status', next.status);
    else if (defaultStatus) params.set('status', ALL);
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
        <select id="status-filter" value={status ?? ''} onChange={(e) => go({ status: e.target.value || undefined })}>
          <option value="">All</option>
          {FILTERS.map((value) => (
            <option key={value} value={value}>
              {STATUS_LABELS[value]}
            </option>
          ))}
        </select>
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
          <p>{status ? `No requests with status “${STATUS_LABELS[status]}”.` : 'No submitted requests yet.'}</p>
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
                    #{row.id} · {row.owner.name} · {row.currency ?? 'No currency'} · updated{' '}
                    {formatDateTime(row.updated_at)}
                  </span>
                </Link>
              </li>
            ))}
          </ul>
          <Pager meta={state.meta} onPage={(next) => go({ status, page: next })} />
        </>
      )}
    </section>
  );
}
