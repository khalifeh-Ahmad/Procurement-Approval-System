'use client';

import Link from 'next/link';
import { useState } from 'react';
import { ProblemNotice } from '@/components/ProblemNotice';
import { StatusBadge } from '@/components/StatusBadge';
import { ApiError } from '@/lib/api/client';
import { formatDateTime } from '@/lib/labels';
import { DecisionPanel } from '@/features/requests/DecisionPanel';
import { ItemsTable } from '@/features/requests/ItemsTable';
import { AssignmentPanel } from './Assignment';
import { ForwardForm, ForwardingSummary } from './Forwarding';
import { Quotations } from './Quotations';
import { StaffHistory } from '@/features/staff/StaffHistory';
import { useStaffRequest } from '@/features/staff/useStaffRequest';

export function ProcurementRequestDetail({ id }: { id: number }) {
  const { state, reload, refresh, replace } = useStaffRequest(id);
  // The last 409/404 from a quotation change or a forward. Nothing was stored; the latest
  // request is fetched behind it so the user can review what changed and decide again.
  const [stale, setStale] = useState<unknown>(null);

  if (state.status === 'loading') {
    return (
      <p className="page-status" role="status">
        Loading request…
      </p>
    );
  }

  if (state.status === 'error') {
    return (
      <ProblemNotice error={state.error} notFoundMessage="This request does not exist.">
        {state.error instanceof ApiError && state.error.status === 404 ? (
          <Link href="/procurement/requests">Back to requests</Link>
        ) : (
          <button type="button" className="button button-secondary" onClick={reload}>
            Try again
          </button>
        )}
      </ProblemNotice>
    );
  }

  const request = state.request;

  function showStale(error: unknown) {
    setStale(error);
    refresh();
  }

  return (
    <article className="stack">
      <p className="back-link">
        <Link href="/procurement/requests">← Requests</Link>
      </p>

      <div className="page-head detail-head">
        <div>
          <h1>{request.title || <em className="muted">Untitled</em>}</h1>
          <p className="muted">
            Request #{request.id} by {request.owner.name} · submitted{' '}
            {formatDateTime(request.history.find((e) => e.event === 'SUBMITTED')?.occurred_at ?? request.created_at)} ·
            updated {formatDateTime(request.updated_at)}
          </p>
        </div>
        <StatusBadge status={request.status} />
      </div>

      {stale !== null && <StaleNotice error={stale} onDismiss={() => setStale(null)} />}

      {request.decision && <DecisionPanel decision={request.decision} />}

      <div className="detail-grid">
        <div className="stack">
          <section className="card" aria-labelledby="details-heading">
            <h2 id="details-heading">Details</h2>
            <dl className="details">
              <dt>Requested by</dt>
              <dd>{request.owner.name}</dd>
              <dt>Department</dt>
              <dd>{request.department?.name ?? <span className="muted">Not recorded</span>}</dd>
              <dt>Currency</dt>
              <dd>{request.currency ?? <span className="muted">Not set</span>}</dd>
              <dt>Justification</dt>
              <dd className="note">{request.justification ?? <span className="muted">Not set</span>}</dd>
            </dl>
          </section>

          <ItemsTable items={request.items} />

          <Quotations
            request={request}
            onChanged={(updated) => {
              setStale(null);
              replace(updated);
            }}
            onStale={showStale}
          />

          {request.forwarding ? (
            <ForwardingSummary request={request} />
          ) : request.allowed_actions.includes('forward') ? (
            <ForwardForm
              request={request}
              onForwarded={(updated) => {
                setStale(null);
                replace(updated);
              }}
              onStale={showStale}
            />
          ) : (
            request.status === 'SUBMITTED' &&
            request.allowed_actions.includes('add_quotation') && (
              <p className="notice notice-info">Add at least one quotation before forwarding the request to the Manager.</p>
            )
          )}
        </div>

        <div className="stack">
          {(request.allowed_actions.includes('assign_manager') ||
            request.allowed_actions.includes('assign_second_manager')) && (
            <AssignmentPanel
              request={request}
              onAssigned={(updated) => {
                setStale(null);
                replace(updated);
              }}
              onStale={showStale}
            />
          )}

          <StaffHistory entries={request.history} twoLevels={request.approval?.levels === 2} />
        </div>
      </div>
    </article>
  );
}

function StaleNotice({ error, onDismiss }: { error: unknown; onDismiss: () => void }) {
  const gone = error instanceof ApiError && error.status === 404;

  return (
    <div className="notice notice-warning" role="alert">
      <p className="notice-title">{gone ? 'This quotation no longer exists' : 'This request has changed'}</p>
      <p>{gone ? 'Someone else removed it.' : (error as Error).message}</p>
      <p>Nothing was saved. The latest version of the request is shown below: review it, then try again.</p>
      <button type="button" className="button button-link" onClick={onDismiss}>
        Dismiss
      </button>
    </div>
  );
}
