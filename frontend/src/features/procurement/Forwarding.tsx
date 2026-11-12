'use client';

import { useState, type FormEvent } from 'react';
import { FieldError, invalidProps, type FieldErrors } from '@/components/FieldError';
import { ProblemNotice } from '@/components/ProblemNotice';
import { ApiError } from '@/lib/api/client';
import { api } from '@/lib/api/endpoints';
import type { StaffRequestDetail } from '@/lib/api/types';
import { formatDateTime } from '@/lib/labels';
import { ManagerSelect } from './Assignment';
import { isStale } from './Quotations';

/**
 * Select a quotation, give the reason, choose the responsible Manager, and forward. Only that
 * Manager will be able to approve or reject the request. The body names
 * the quotation revision this screen shows: if the quotations changed since, the API refuses
 * (409 QUOTATIONS_CHANGED) and the user must review the latest list and forward again. This
 * form never retries on its own with a newer revision.
 */
export function ForwardForm({
  request,
  onForwarded,
  onStale,
}: {
  request: StaffRequestDetail;
  onForwarded: (request: StaffRequestDetail) => void;
  onStale: (error: unknown) => void;
}) {
  const [selected, setSelected] = useState<number | null>(null);
  const [reason, setReason] = useState('');
  const [managerId, setManagerId] = useState<number | null>(null);
  const [errors, setErrors] = useState<FieldErrors>({});
  const [problem, setProblem] = useState<unknown>(null);
  const [pending, setPending] = useState(false);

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
                onChange={() => setSelected(quotation.id)}
              />
              <span>
                {quotation.supplier_name} — {quotation.total_amount} {quotation.currency}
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

        <ManagerSelect
          id="forward-manager"
          label="Manager who decides"
          value={managerId}
          onChange={setManagerId}
          errors={errors.assigned_manager_id}
        />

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
  const original = snapshot?.assigned_manager ?? null;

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
        <dt>Manager who decides</dt>
        <dd>
          {current?.name ?? <span className="muted">Not assigned</span>}
          {original && original.id !== current?.id && (
            <span className="muted"> (forwarded to {original.name})</span>
          )}
        </dd>
        <dt>Quotation revision</dt>
        <dd>{snapshot?.quotation_revision ?? request.quotation_revision}</dd>
      </dl>
    </section>
  );
}
