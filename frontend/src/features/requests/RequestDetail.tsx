'use client';

import Link from 'next/link';
import { useState } from 'react';
import { ProblemNotice } from '@/components/ProblemNotice';
import { StatusBadge } from '@/components/StatusBadge';
import { ApiError } from '@/lib/api/client';
import { api } from '@/lib/api/endpoints';
import { formatDateTime } from '@/lib/labels';
import { DecisionPanel } from './DecisionPanel';
import { History } from './History';
import { ItemsTable } from './ItemsTable';
import { useRequest } from './useRequest';

export function RequestDetail({ id }: { id: number }) {
  const { state, reload, replace } = useRequest(id);
  const [submitting, setSubmitting] = useState(false);
  const [actionError, setActionError] = useState<unknown>(null);

  if (state.status === 'loading') {
    return (
      <p className="page-status" role="status">
        Loading request…
      </p>
    );
  }

  if (state.status === 'error') {
    return (
      <ProblemNotice error={state.error}>
        {state.error instanceof ApiError && state.error.status === 404 ? (
          <Link href="/requests">Back to my requests</Link>
        ) : (
          <button type="button" className="button button-secondary" onClick={reload}>
            Try again
          </button>
        )}
      </ProblemNotice>
    );
  }

  const request = state.request;
  const can = (action: string) => request.allowed_actions.includes(action);

  async function submit() {
    setSubmitting(true);
    setActionError(null);
    try {
      replace(await api.submit(id));
    } catch (error) {
      setActionError(error);
    } finally {
      setSubmitting(false);
    }
  }

  return (
    <article className="stack">
      <p className="back-link">
        <Link href="/requests">← My requests</Link>
      </p>

      <div className="page-head detail-head">
        <div>
          <h1>{request.title || <em className="muted">Untitled draft</em>}</h1>
          <p className="muted">
            Request #{request.id} · created {formatDateTime(request.created_at)} · updated{' '}
            {formatDateTime(request.updated_at)}
          </p>
        </div>
        <StatusBadge status={request.status} />
      </div>

      <ProblemNotice
        error={actionError}
        onReload={() => {
          setActionError(null);
          reload();
        }}
      >
        {actionError instanceof ApiError && actionError.code === 'SUBMISSION_INCOMPLETE' && can('edit') && (
          <Link href={`/requests/${id}/edit`}>Edit the draft to fix these</Link>
        )}
      </ProblemNotice>

      {(can('edit') || can('submit')) && (
        <div className="actions">
          {can('edit') && (
            <Link href={`/requests/${id}/edit`} className="button button-secondary">
              Edit draft
            </Link>
          )}
          {can('submit') && (
            <button type="button" className="button" onClick={submit} disabled={submitting}>
              {submitting ? 'Submitting…' : 'Submit request'}
            </button>
          )}
        </div>
      )}

      {request.decision && <DecisionPanel decision={request.decision} />}

      <div className="detail-grid">
        <div className="stack">
          <section className="card" aria-labelledby="details-heading">
            <h2 id="details-heading">Details</h2>
            <dl className="details">
              <dt>Currency</dt>
              <dd>{request.currency ?? <span className="muted">Not set</span>}</dd>
              <dt>Justification</dt>
              <dd className="note">{request.justification ?? <span className="muted">Not set</span>}</dd>
            </dl>
          </section>

          <ItemsTable items={request.items} />
        </div>

        <div className="stack">
          <History entries={request.history} />
        </div>
      </div>
    </article>
  );
}
