'use client';

import { useState, type FormEvent } from 'react';
import { FieldError, type FieldErrors } from '@/components/FieldError';
import { ProblemNotice } from '@/components/ProblemNotice';
import { ApiError } from '@/lib/api/client';
import { api } from '@/lib/api/endpoints';
import type { StaffRequestDetail } from '@/lib/api/types';
import { isStale } from '@/features/procurement/Quotations';

export type Decision = 'approve' | 'reject';

/** What the Manager typed for a decision the API did not record. */
export interface UnsentNote {
  decision: Decision;
  text: string;
}

// Contract §5.1: said next to both fields, before submission. The note is never an internal note.
const VISIBLE_TO_REQUESTER =
  'Visible to the requester. Do not include supplier names, amounts, budget figures or the recommendation.';

/**
 * Approve with an optional comment, or reject with a required reason. Each button appears only
 * when `allowed_actions` lists it; the API checks the role and the state again. One decision at a
 * time: while one is being sent, both buttons are disabled. The body names the approval level on
 * screen, so a decision meant for one level is never recorded at another. On a 409/404, or a 403
 * NOT_ASSIGNED_MANAGER, the decision was not recorded: the caller loads the latest request, and any
 * form it still offers starts empty. Nothing is ever resent, and the other decision is never tried
 * in its place.
 */
export function DecisionForms({
  request,
  onDecided,
  onStale,
}: {
  request: StaffRequestDetail;
  onDecided: (request: StaffRequestDetail) => void;
  onStale: (error: unknown, unsent: UnsentNote) => void;
}) {
  const canApprove = request.allowed_actions.includes('approve');
  const canReject = request.allowed_actions.includes('reject');
  const [comment, setComment] = useState('');
  const [reason, setReason] = useState('');
  const [pending, setPending] = useState<Decision | null>(null);
  const [errors, setErrors] = useState<{ decision: Decision; fields: FieldErrors } | null>(null);
  const [problem, setProblem] = useState<unknown>(null);

  const approval = request.approval;
  if (!approval || (!canApprove && !canReject)) return null;

  const level = approval.current_level;
  const approveLabel = approval.levels === 1 ? 'Approve' : level === 1 ? 'Approve (first of two)' : 'Approve (final approval)';

  async function decide(decision: Decision, event: FormEvent) {
    event.preventDefault();
    setPending(decision);
    setErrors(null);
    setProblem(null);

    try {
      // Sent as typed; the API trims, stores a blank comment as null and refuses a blank reason.
      onDecided(
        decision === 'approve'
          ? await api.approve(request.id, {
              comment: comment.trim() === '' ? null : comment,
              expected_approval_level: level,
            })
          : await api.reject(request.id, { reason, expected_approval_level: level }),
      );
    } catch (error) {
      // 403 NOT_ASSIGNED_MANAGER: the request was reassigned while this screen was open. Handled
      // like a stale screen: nothing was stored, the latest request is loaded, nothing is resent.
      if (isStale(error) || (error instanceof ApiError && error.code === 'NOT_ASSIGNED_MANAGER')) {
        setComment('');
        setReason('');
        onStale(error, { decision, text: decision === 'approve' ? comment : reason });
        return;
      }
      if (error instanceof ApiError && error.status === 422) setErrors({ decision, fields: error.errors });
      setProblem(error);
    } finally {
      setPending(null);
    }
  }

  const approveErrors = errors?.decision === 'approve' ? errors.fields.comment : undefined;
  const rejectErrors = errors?.decision === 'reject' ? errors.fields.reason : undefined;

  return (
    <section className="card stack" aria-labelledby="decide-heading">
      <h2 id="decide-heading">Your decision</h2>
      <p className="muted">
        {approval.levels === 1
          ? 'There is one decision. Once recorded, it is final and cannot be changed.'
          : level === 1
            ? `This is approval 1 of 2. Approving passes the request to ${approval.second_manager?.name} for the final approval; rejecting is final. Neither can be undone.`
            : 'This is approval 2 of 2, the final approval. Once recorded, your decision is final and cannot be changed.'}
      </p>
      <ProblemNotice error={problem} />

      <div className="decision-forms">
        {canApprove && (
          <form className="stack" onSubmit={(e) => decide('approve', e)} noValidate aria-label="Approve">
            <div className="field">
              <label htmlFor="approve-comment">Comment (optional)</label>
              <p id="approve-comment-hint" className="field-hint">
                {VISIBLE_TO_REQUESTER}
              </p>
              <textarea
                id="approve-comment"
                rows={4}
                value={comment}
                onChange={(e) => setComment(e.target.value)}
                aria-invalid={Boolean(approveErrors)}
                aria-describedby={approveErrors ? 'approve-comment-hint approve-comment-error' : 'approve-comment-hint'}
              />
              <FieldError id="approve-comment-error" messages={approveErrors} />
            </div>
            <div className="actions">
              <button type="submit" className="button" disabled={pending !== null}>
                {pending === 'approve' ? 'Approving…' : approveLabel}
              </button>
            </div>
          </form>
        )}

        {canReject && (
          <form className="stack" onSubmit={(e) => decide('reject', e)} noValidate aria-label="Reject">
            <div className="field">
              <label htmlFor="reject-reason">Reason for rejecting</label>
              <p id="reject-reason-hint" className="field-hint">
                {VISIBLE_TO_REQUESTER}
              </p>
              <textarea
                id="reject-reason"
                rows={4}
                value={reason}
                onChange={(e) => setReason(e.target.value)}
                aria-invalid={Boolean(rejectErrors)}
                aria-describedby={rejectErrors ? 'reject-reason-hint reject-reason-error' : 'reject-reason-hint'}
              />
              <FieldError id="reject-reason-error" messages={rejectErrors} />
            </div>
            <div className="actions">
              <button type="submit" className="button button-danger" disabled={pending !== null}>
                {pending === 'reject' ? 'Rejecting…' : 'Reject'}
              </button>
            </div>
          </form>
        )}
      </div>
    </section>
  );
}
