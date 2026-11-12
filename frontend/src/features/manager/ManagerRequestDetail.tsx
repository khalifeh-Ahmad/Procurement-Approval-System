'use client';

import Link from 'next/link';
import { useEffect, useRef, useState } from 'react';
import { ProblemNotice } from '@/components/ProblemNotice';
import { StatusBadge } from '@/components/StatusBadge';
import { ApiError } from '@/lib/api/client';
import type { StaffRequestDetail } from '@/lib/api/types';
import { STATUS_LABELS, formatDateTime } from '@/lib/labels';
import { ForwardingSummary } from '@/features/procurement/Forwarding';
import { Quotations } from '@/features/procurement/Quotations';
import { DecisionPanel } from '@/features/requests/DecisionPanel';
import { ItemsTable } from '@/features/requests/ItemsTable';
import { StaffHistory } from '@/features/staff/StaffHistory';
import { useStaffRequest } from '@/features/staff/useStaffRequest';
import { DecisionForms, type UnsentNote } from './DecisionForms';

interface Refused {
  error: unknown;
  unsent: UnsentNote;
}

export function ManagerRequestDetail({ id }: { id: number }) {
  const { state, reload, refresh, replace } = useStaffRequest(id);
  // The last decision the API refused with 409/404. Nothing was stored; the latest request is
  // fetched behind it, so the page shows what actually happened instead of the stale screen.
  const [refused, setRefused] = useState<Refused | null>(null);
  // After deciding, the forms (lower down) disappear: bring the recorded decision into view.
  const [decidedHere, setDecidedHere] = useState(false);
  const decisionRef = useRef<HTMLDivElement>(null);

  useEffect(() => {
    if (decidedHere) decisionRef.current?.scrollIntoView?.({ block: 'start' });
  }, [decidedHere]);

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
          <Link href="/manager/requests">Back to requests</Link>
        ) : (
          <button type="button" className="button button-secondary" onClick={reload}>
            Try again
          </button>
        )}
      </ProblemNotice>
    );
  }

  const request = state.request;

  return (
    <article className="stack">
      <p>
        <Link href="/manager/requests">← Requests</Link>
      </p>

      <div className="page-head">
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

      {refused && <RefusedNotice refused={refused} request={request} onDismiss={() => setRefused(null)} />}

      {request.decision && (
        <div ref={decisionRef}>
          <DecisionPanel decision={request.decision} />
        </div>
      )}

      <ForwardingSummary request={request} heading="Procurement recommendation" />

      <section className="card" aria-labelledby="details-heading">
        <h2 id="details-heading">Details</h2>
        <dl className="details">
          <dt>Requested by</dt>
          <dd>{request.owner.name}</dd>
          <dt>Currency</dt>
          <dd>{request.currency ?? <span className="muted">Not set</span>}</dd>
          <dt>Justification</dt>
          <dd className="note">{request.justification ?? <span className="muted">Not set</span>}</dd>
        </dl>
      </section>

      <ItemsTable items={request.items} />

      <Quotations
        request={request}
        intro="Recorded by Procurement. The highlighted quotation is the one they recommend."
      />

      <DecisionForms
        request={request}
        onDecided={(updated) => {
          setRefused(null);
          setDecidedHere(true);
          replace(updated);
        }}
        onStale={(error, unsent) => {
          setRefused({ error, unsent });
          refresh();
        }}
      />

      <StaffHistory entries={request.history} />
    </article>
  );
}

/**
 * Why the Manager's decision was not recorded, and what the request looks like now. The status
 * and decision come from the request loaded after the refusal, not from the stale screen.
 */
function RefusedNotice({
  refused,
  request,
  onDismiss,
}: {
  refused: Refused;
  request: StaffRequestDetail;
  onDismiss: () => void;
}) {
  const { error, unsent } = refused;
  const expected = error instanceof ApiError ? error.details.current_status : undefined;
  // Until the latest copy arrives the page still shows the old status.
  const loaded = expected === undefined || request.status === expected;
  const decision = request.decision;
  const ref = useRef<HTMLDivElement>(null);

  // The forms are further down the page: bring the user to the outcome at the top.
  useEffect(() => {
    ref.current?.focus();
    ref.current?.scrollIntoView?.({ block: 'start' });
  }, [refused]);

  return (
    <div ref={ref} tabIndex={-1} className="notice notice-warning" role="alert">
      <p className="notice-title">Your decision was not recorded</p>
      {!loaded ? (
        <p>Loading the latest version of the request…</p>
      ) : decision ? (
        <p>
          This request was already {decision.outcome === 'APPROVED' ? 'approved' : 'rejected'} by{' '}
          {decision.decided_by.name} on {formatDateTime(decision.decided_at)}. Their decision is shown below.
        </p>
      ) : (
        <p>The request is now “{STATUS_LABELS[request.status]}”, so it cannot be decided.</p>
      )}
      {unsent.text.trim() !== '' && (
        <>
          <p>Your {unsent.decision === 'approve' ? 'comment' : 'reason'} was not saved:</p>
          <p className="note">{unsent.text}</p>
        </>
      )}
      <button type="button" className="button button-link" onClick={onDismiss}>
        Dismiss
      </button>
    </div>
  );
}
