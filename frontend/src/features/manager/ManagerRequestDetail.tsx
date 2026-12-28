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
import { currentApprover } from '@/features/staff/approval';
import { BudgetPanel } from '@/features/staff/BudgetPanel';
import { DecisionPanel } from '@/features/requests/DecisionPanel';
import { ItemsTable } from '@/features/requests/ItemsTable';
import { StaffHistory } from '@/features/staff/StaffHistory';
import { useStaffRequest } from '@/features/staff/useStaffRequest';
import { DecisionForms, type UnsentNote } from './DecisionForms';

interface Refused {
  error: unknown;
  unsent: UnsentNote;
  /** The request on screen when it was refused. */
  stale: StaffRequestDetail;
}

const canDecide = (request: StaffRequestDetail) =>
  request.allowed_actions.includes('approve') || request.allowed_actions.includes('reject');

export function ManagerRequestDetail({ id }: { id: number }) {
  const { state, reload, refresh, replace } = useStaffRequest(id);
  // The last decision the API refused with 409/404. Nothing was stored; the latest request is
  // fetched behind it, so the page shows what actually happened instead of the stale screen.
  const [refused, setRefused] = useState<Refused | null>(null);
  // After deciding, the forms (lower down) disappear: bring what was recorded into view.
  const [decidedHere, setDecidedHere] = useState(false);
  const decisionRef = useRef<HTMLDivElement>(null);

  useEffect(() => {
    if (!decidedHere) return;
    decisionRef.current?.focus();
    decisionRef.current?.scrollIntoView?.({ block: 'start' });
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
      <p className="back-link">
        <Link href="/manager/requests">← Requests</Link>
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

      {refused && <RefusedNotice refused={refused} request={request} onDismiss={() => setRefused(null)} />}

      {request.decision && (
        <div ref={decisionRef} tabIndex={-1}>
          <DecisionPanel decision={request.decision} />
        </div>
      )}

      {decidedHere && request.status === 'PENDING_APPROVAL' ? (
        <div ref={decisionRef} tabIndex={-1} className="notice notice-success" role="status">
          <p className="notice-title">Your approval was recorded</p>
          <p>The request now awaits {currentApprover(request)?.name}, who gives the final approval.</p>
        </div>
      ) : (
        // The refused notice already says who decides now.
        !refused && <NotYoursNotice request={request} />
      )}

      <div className="detail-grid">
        <div className="stack">
          <ForwardingSummary request={request} heading="Procurement recommendation" />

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
            intro="Recorded by Procurement. The highlighted quotation is the one they recommend."
          />

          <BudgetPanel request={request} />

          <DecisionForms
            request={request}
            onDecided={(updated) => {
              setRefused(null);
              setDecidedHere(true);
              replace(updated);
            }}
            onStale={(error, unsent) => {
              setRefused({ error, unsent, stale: request });
              refresh();
            }}
          />
        </div>

        <div className="stack">
          <StaffHistory entries={request.history} twoLevels={request.approval?.levels === 2} />
        </div>
      </div>
    </article>
  );
}

/**
 * A pending request this Manager may read but not decide: assigned to someone else, or (forwarded
 * before Managers were assigned) to no one yet. With two approvals it names the current level's Manager.
 * `allowed_actions` says whether the caller may decide.
 */
function NotYoursNotice({ request }: { request: StaffRequestDetail }) {
  if (request.status !== 'PENDING_APPROVAL' || canDecide(request)) return null;

  const approver = currentApprover(request);

  return (
    <p className="notice notice-info">
      {approver
        ? request.approval?.levels === 2
          ? `Approval ${request.approval.current_level} of 2 is assigned to ${approver.name}. Only they can approve or reject this request now.`
          : `Assigned to ${approver.name}. Only they can approve or reject this request.`
        : 'No Manager is assigned yet. Procurement must assign one before this request can be decided.'}
    </p>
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
  const { error, unsent, stale } = refused;
  const code = error instanceof ApiError ? error.code : undefined;
  // Until the latest copy arrives the page still shows the request that was refused. Its status alone
  // cannot tell: it stays "Pending approval" when only the level or the Manager changed.
  const loaded = request !== stale;
  const decision = request.decision;
  const approver = currentApprover(request);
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
      ) : canDecide(request) ? (
        <p>The request still awaits your decision. Review the latest version below, then decide again.</p>
      ) : code === 'APPROVAL_LEVEL_CHANGED' ? (
        <p>
          Level 1 was already approved by {request.assigned_manager?.name}. The request now awaits {approver?.name}.
        </p>
      ) : code === 'NOT_ASSIGNED_MANAGER' ? (
        <p>
          {approver
            ? `This request is now assigned to ${approver.name}. Only they can approve or reject it.`
            : 'This request has no assigned Manager. Procurement must assign one before it can be decided.'}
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
