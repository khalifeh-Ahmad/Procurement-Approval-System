'use client';

import { useState, type FormEvent } from 'react';
import { FieldError, invalidProps, type FieldErrors } from '@/components/FieldError';
import { ProblemNotice } from '@/components/ProblemNotice';
import { ApiError } from '@/lib/api/client';
import { api } from '@/lib/api/endpoints';
import type { ApprovalThreshold, StaffRequestDetail, UserRef } from '@/lib/api/types';
import { formatDateTime } from '@/lib/labels';
import { describeLevel } from '@/features/staff/approval';
import { OverBudgetBadge } from '@/features/staff/BudgetPanel';
import { ManagerSelect, useManagers } from './Assignment';
import { isStale } from './Quotations';

/** The threshold exactly as the API sends it. It is a demo policy, and every screen that shows it says so. */
const describeThreshold = ({ amount, currency }: ApprovalThreshold) => `${amount} ${currency} or more (demo policy)`;

/**
 * Select a quotation, give the reason, choose the responsible Manager, and forward. Only that
 * Manager will be able to approve or reject the request. When the API says the chosen quotation
 * needs two approvals, a second, different Manager is chosen for the final one. The body names
 * the quotation revision this screen shows: if the quotations changed since, the API refuses
 * (409 QUOTATIONS_CHANGED) and the user must review the latest list and forward again. This
 * form never retries on its own with a newer revision. A refusal because of the budget (422) keeps
 * everything that was entered; the caller loads the latest figures behind it.
 */
export function ForwardForm({
  request,
  onForwarded,
  onBudgetRefused,
  onStale,
}: {
  request: StaffRequestDetail;
  onForwarded: (request: StaffRequestDetail) => void;
  onBudgetRefused: () => void;
  onStale: (error: unknown) => void;
}) {
  const [selected, setSelected] = useState<number | null>(null);
  const [reason, setReason] = useState('');
  const [managerId, setManagerId] = useState<number | null>(null);
  const [secondManagerId, setSecondManagerId] = useState<number | null>(null);
  const managers = useManagers();
  const [errors, setErrors] = useState<FieldErrors>({});
  const [problem, setProblem] = useState<unknown>(null);
  const [pending, setPending] = useState(false);
  const chosen = request.quotations.find((quotation) => quotation.id === selected);
  const twoLevels = chosen?.approval_levels_if_selected === 2;

  async function handleSubmit(event: FormEvent) {
    event.preventDefault();
    setPending(true);
    setErrors({});
    setProblem(null);

    try {
      onForwarded(
        await api.forward(request.id, {
          selected_quotation_id: selected,
          recommendation_reason: reason,
          expected_quotation_revision: request.quotation_revision,
          assigned_manager_id: managerId,
          second_manager_id: twoLevels ? secondManagerId : null,
        }),
      );
    } catch (error) {
      if (isStale(error)) {
        // The choice was made on quotations that are no longer current: make the user choose again.
        setSelected(null);
        onStale(error);
      } else {
        if (error instanceof ApiError && error.status === 422) setErrors(error.errors);
        setProblem(error);
        if (error instanceof ApiError && ['NO_BUDGET', 'BUDGET_EXCEEDED'].includes(error.code)) onBudgetRefused();
      }
    } finally {
      setPending(false);
    }
  }

  return (
    <section className="card" aria-labelledby="forward-heading">
      <form className="stack" onSubmit={handleSubmit} noValidate aria-labelledby="forward-heading">
        <h2 id="forward-heading">Forward to the Manager</h2>
        <ProblemNotice error={problem} />

        <fieldset className="field" {...invalidProps(errors.selected_quotation_id, 'forward-selection-error')}>
          <legend>Recommended quotation</legend>
          {request.quotations.map((quotation) => (
            <label key={quotation.id} className="choice">
              <input
                type="radio"
                name="selected_quotation_id"
                value={quotation.id}
                checked={selected === quotation.id}
                onChange={() => {
                  setSelected(quotation.id);
                  if (quotation.approval_levels_if_selected !== 2) setSecondManagerId(null);
                }}
              />
              <span>
                {quotation.supplier_name} — {quotation.total_amount} {quotation.currency}
                <OverBudgetBadge request={request} quotation={quotation} />
              </span>
            </label>
          ))}
          <FieldError id="forward-selection-error" messages={errors.selected_quotation_id} />
        </fieldset>

        <div className="field">
          <label htmlFor="recommendation-reason">Recommendation reason</label>
          <textarea
            id="recommendation-reason"
            rows={4}
            value={reason}
            onChange={(e) => setReason(e.target.value)}
            {...invalidProps(errors.recommendation_reason, 'recommendation-reason-error')}
          />
          <FieldError id="recommendation-reason-error" messages={errors.recommendation_reason} />
        </div>

        {twoLevels && (
          <p className="notice notice-info">
            Needs two approvals{request.approval_policy && `: ${describeThreshold(request.approval_policy)}`}.
          </p>
        )}

        <ManagerSelect
          id="forward-manager"
          label={twoLevels ? 'First Manager' : 'Manager who decides'}
          managers={managers}
          value={managerId}
          onChange={(id) => {
            setManagerId(id);
            // Possible while the second choice is hidden: the two must stay different.
            if (id === secondManagerId) setSecondManagerId(null);
          }}
          errors={errors.assigned_manager_id}
          exclude={twoLevels ? [secondManagerId] : []}
        />

        {twoLevels && (
          <ManagerSelect
            id="forward-second-manager"
            label="Second Manager (final approval)"
            managers={managers}
            value={secondManagerId}
            onChange={setSecondManagerId}
            errors={errors.second_manager_id}
            exclude={[managerId]}
          />
        )}

        <p className="muted">
          You are forwarding quotation revision {request.quotation_revision}. After forwarding, the quotations can no
          longer be changed.
        </p>

        <div className="actions">
          <button type="submit" className="button" disabled={pending}>
            {pending ? 'Forwarding…' : 'Forward to Manager'}
          </button>
        </div>
      </form>
    </section>
  );
}

/**
 * What was forwarded, read-only. Supplier and amount come from the copy taken at forwarding. The
 * Manager shown is the CURRENT one; if Procurement changed it, the one chosen at forwarding is noted.
 * With two approvals, each level says who it belongs to and whether it is done, waiting or next.
 */
export function ForwardingSummary({
  request,
  heading = 'Forwarded to the Manager',
}: {
  request: StaffRequestDetail;
  heading?: string;
}) {
  const forwarding = request.forwarding;
  if (!forwarding) return null;

  const snapshot = request.history.find((entry) => entry.event === 'FORWARDED')?.forwarding_snapshot ?? null;
  const quotation = request.quotations.find((q) => q.id === forwarding.selected_quotation_id);
  const supplier = snapshot?.supplier_name ?? quotation?.supplier_name;
  const amount = snapshot ? `${snapshot.total_amount} ${snapshot.currency}` : quotation && `${quotation.total_amount} ${quotation.currency}`;
  const current = request.assigned_manager;
  const approval = request.approval;

  return (
    <section className="card forwarded" aria-labelledby="forwarded-heading">
      <h2 id="forwarded-heading">{heading}</h2>
      <dl className="details">
        <dt>Selected quotation</dt>
        <dd>
          {supplier ?? <span className="muted">Unknown</span>} — {amount}
        </dd>
        <dt>Recommendation</dt>
        <dd className="note">{forwarding.recommendation_reason}</dd>
        <dt>Forwarded by</dt>
        <dd>
          {forwarding.forwarded_by?.name ?? <span className="muted">Unknown</span>}
          {forwarding.forwarded_at && (
            <>
              {' · '}
              <time dateTime={forwarding.forwarded_at}>{formatDateTime(forwarding.forwarded_at)}</time>
            </>
          )}
        </dd>
        {approval?.levels === 2 ? (
          <>
            <dt>Approvals needed</dt>
            <dd>Two{approval.threshold && `, for ${describeThreshold(approval.threshold)}`}</dd>
            <dt>Level 1</dt>
            <dd>
              {describeLevel(request, 1)}
              <ForwardedTo original={snapshot?.assigned_manager} current={current} />
            </dd>
            <dt>Level 2</dt>
            <dd>
              {describeLevel(request, 2)}
              <ForwardedTo original={snapshot?.second_manager} current={approval.second_manager} />
            </dd>
          </>
        ) : (
          <>
            <dt>Manager who decides</dt>
            <dd>
              {current?.name ?? <span className="muted">Not assigned</span>}
              <ForwardedTo original={snapshot?.assigned_manager} current={current} />
            </dd>
          </>
        )}
        <dt>Quotation revision</dt>
        <dd>{snapshot?.quotation_revision ?? request.quotation_revision}</dd>
      </dl>
    </section>
  );
}

/** Names the Manager chosen at forwarding if Procurement changed them since. */
function ForwardedTo({ original, current }: { original?: UserRef | null; current: UserRef | null }) {
  if (!original || original.id === current?.id) return null;

  return <span className="muted"> (forwarded to {original.name})</span>;
}
