'use client';

import Link from 'next/link';
import { useEffect, useState } from 'react';
import { usePathname, useRouter, useSearchParams } from 'next/navigation';
import { ProblemNotice } from '@/components/ProblemNotice';
import { StatusBadge } from '@/components/StatusBadge';
import { api } from '@/lib/api/endpoints';
import type { EmployeeRequestSummary, PageMeta } from '@/lib/api/types';
import { STATUS_LABELS, STATUSES, formatDateTime, isStatus } from '@/lib/labels';

type ListState =
  | { status: 'loading' }
  | { status: 'error'; error: unknown }
  | { status: 'ready'; rows: EmployeeRequestSummary[]; meta: PageMeta };

export function RequestList() {
  const router = useRouter();
  const pathname = usePathname();
  const searchParams = useSearchParams();

  const rawStatus = searchParams.get('status');
  const status = isStatus(rawStatus) ? rawStatus : undefined;
  const page = Math.max(1, Number.parseInt(searchParams.get('page') ?? '1', 10) || 1);

  const [state, setState] = useState<ListState>({ status: 'loading' });
  const [attempt, setAttempt] = useState(0);

  useEffect(() => {
    let active = true;

    api
      .listRequests({ status, page })
      .then((result) => active && setState({ status: 'ready', rows: result.data, meta: result.meta }))
      .catch((error: unknown) => active && setState({ status: 'error', error }));

    return () => {
      active = false;
    };
  }, [status, page, attempt]);

  function go(next: { status?: string; page?: number }) {
    const params = new URLSearchParams();
    if (next.status) params.set('status', next.status);
    if (next.page && next.page > 1) params.set('page', String(next.page));
    const query = params.toString();
    setState({ status: 'loading' });
    router.push(query ? `${pathname}?${query}` : pathname);
  }

  return (
    <section>
      <div className="page-head">
        <h1>My requests</h1>
        <Link href="/requests/new" className="button">
          New request
        </Link>
      </div>

      <div className="toolbar">
        <label htmlFor="status-filter">Status</label>
        <select id="status-filter" value={status ?? ''} onChange={(e) => go({ status: e.target.value || undefined })}>
          <option value="">All</option>
          {STATUSES.map((value) => (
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
          <p>{status ? `No requests with status “${STATUS_LABELS[status]}”.` : 'You have no requests yet.'}</p>
          {!status && <Link href="/requests/new">Create your first request</Link>}
        </div>
      )}

      {state.status === 'ready' && state.rows.length > 0 && (
        <>
          <ul className="request-list" aria-label="Requests">
            {state.rows.map((row) => (
              <li key={row.id}>
                <Link href={`/requests/${row.id}`} className="request-row">
                  <span className="request-row-title">{row.title || <em className="muted">Untitled draft</em>}</span>
                  <StatusBadge status={row.status} />
                  <span className="muted request-row-meta">
                    #{row.id} · {row.currency ?? 'No currency'} · updated {formatDateTime(row.updated_at)}
                  </span>
                </Link>
              </li>
            ))}
          </ul>

          {state.meta.last_page > 1 && (
            <nav className="pager" aria-label="Pages">
              <button
                type="button"
                className="button button-secondary"
                disabled={state.meta.current_page <= 1}
                onClick={() => go({ status, page: state.meta.current_page - 1 })}
              >
                Previous
              </button>
              <span className="muted">
                Page {state.meta.current_page} of {state.meta.last_page}
              </span>
              <button
                type="button"
                className="button button-secondary"
                disabled={state.meta.current_page >= state.meta.last_page}
                onClick={() => go({ status, page: state.meta.current_page + 1 })}
              >
                Next
              </button>
            </nav>
          )}
        </>
      )}
    </section>
  );
}
