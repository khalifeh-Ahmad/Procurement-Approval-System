'use client';

import { useEffect, useState, type FormEvent, type ReactNode } from 'react';
import { FieldError, invalidProps, type FieldErrors } from '@/components/FieldError';
import { ProblemNotice } from '@/components/ProblemNotice';
import { ApiError } from '@/lib/api/client';
import { api } from '@/lib/api/endpoints';
import type { Quotation, StaffRequestDetail } from '@/lib/api/types';
import { formatDateTime } from '@/lib/labels';
import { OverBudgetBadge } from '@/features/staff/BudgetPanel';
import { SupplierPicker } from './SupplierPicker';

/** A 409 (the request changed) or 404 (the quotation is gone): nothing was stored, reload. */
export const isStale = (error: unknown) => error instanceof ApiError && (error.status === 409 || error.status === 404);

type Editing = { mode: 'add' } | { mode: 'edit'; quotation: Quotation } | null;

const PROCUREMENT_INTRO =
  'The revision goes up by one each time a quotation is added, edited or removed. Forwarding is accepted only for ' +
  'the revision shown here, so the Manager gets a recommendation based on the quotations you saw.';

/**
 * The request's quotations and its quotation revision. Which buttons appear comes from
 * `allowed_actions` (none for the Manager, so the list is read-only there); every change answers
 * with the full updated request (new revision included).
 */
export function Quotations({
  request,
  onChanged = () => undefined,
  onStale = () => undefined,
  intro = PROCUREMENT_INTRO,
}: {
  request: StaffRequestDetail;
  onChanged?: (request: StaffRequestDetail) => void;
  onStale?: (error: unknown) => void;
  intro?: ReactNode;
}) {
  const can = (action: string) => request.allowed_actions.includes(action);
  const [editing, setEditing] = useState<Editing>(null);
  const [confirmDelete, setConfirmDelete] = useState<number | null>(null);
  const [deleting, setDeleting] = useState(false);
  const [problem, setProblem] = useState<unknown>(null);
  const selectedId = request.forwarding?.selected_quotation_id ?? null;

  async function remove(quotation: Quotation) {
    setDeleting(true);
    setProblem(null);
    try {
      onChanged(await api.deleteQuotation(request.id, quotation.id));
      setConfirmDelete(null);
    } catch (error) {
      setConfirmDelete(null);
      if (isStale(error)) onStale(error);
      else setProblem(error);
    } finally {
      setDeleting(false);
    }
  }

  return (
    <section className="card stack" aria-labelledby="quotations-heading">
      <div className="section-head">
        <h2 id="quotations-heading">Quotations</h2>
        <p className="revision" data-testid="quotation-revision">
          Quotation revision <strong>{request.quotation_revision}</strong>
        </p>
      </div>
      <p className="muted">{intro}</p>

      <ProblemNotice error={problem} />

      {request.quotations.length === 0 ? (
        <p className="muted">No quotations yet.</p>
      ) : (
        <table className="items-table">
          <thead>
            <tr>
              <th scope="col">Supplier</th>
              <th scope="col" className="numeric">
                Total
              </th>
              <th scope="col" className="col-updated">
                Updated
              </th>
              {(can('update_quotation') || can('delete_quotation')) && (
                <th scope="col">
                  <span className="visually-hidden">Actions</span>
                </th>
              )}
            </tr>
          </thead>
          <tbody>
            {request.quotations.map((quotation) => (
              <tr key={quotation.id} className={quotation.id === selectedId ? 'row-selected' : undefined}>
                <td>
                  {quotation.supplier_name}
                  {quotation.id === selectedId && <span className="badge badge-selected">Selected</span>}
                  <OverBudgetBadge request={request} quotation={quotation} />
                </td>
                <td className="numeric">
                  {/* Shown exactly as the API sends it: a decimal string, never parsed as a number. */}
                  {quotation.total_amount} {quotation.currency}
                </td>
                <td className="muted col-updated">{formatDateTime(quotation.updated_at)}</td>
                {(can('update_quotation') || can('delete_quotation')) && (
                  <td className="row-actions">
                    {confirmDelete === quotation.id ? (
                      <span role="group" aria-label={`Confirm deleting the quotation from ${quotation.supplier_name}`}>
                        <button
                          type="button"
                          className="button button-danger"
                          onClick={() => remove(quotation)}
                          disabled={deleting}
                        >
                          {deleting ? 'Deleting…' : 'Confirm delete'}
                        </button>
                        <button type="button" className="button button-link" onClick={() => setConfirmDelete(null)}>
                          Cancel
                        </button>
                      </span>
                    ) : (
                      <>
                        {can('update_quotation') && (
                          <button
                            type="button"
                            className="button button-link"
                            aria-label={`Edit the quotation from ${quotation.supplier_name}`}
                            onClick={() => setEditing({ mode: 'edit', quotation })}
                          >
                            Edit
                          </button>
                        )}
                        {can('delete_quotation') && (
                          <button
                            type="button"
                            className="button button-link"
                            aria-label={`Delete the quotation from ${quotation.supplier_name}`}
                            onClick={() => setConfirmDelete(quotation.id)}
                          >
                            Delete
                          </button>
                        )}
                      </>
                    )}
                  </td>
                )}
              </tr>
            ))}
          </tbody>
        </table>
      )}

      {editing ? (
        <QuotationForm
          key={editing.mode === 'edit' ? editing.quotation.id : 'add'}
          request={request}
          quotation={editing.mode === 'edit' ? editing.quotation : undefined}
          onSaved={(updated) => {
            setEditing(null);
            onChanged(updated);
          }}
          onCancel={() => setEditing(null)}
          onStale={(error) => {
            setEditing(null);
            onStale(error);
          }}
        />
      ) : (
        can('add_quotation') && (
          <div>
            <button type="button" className="button button-secondary" onClick={() => setEditing({ mode: 'add' })}>
              Add quotation
            </button>
          </div>
        )
      )}
    </section>
  );
}

function QuotationForm({
  request,
  quotation,
  onSaved,
  onCancel,
  onStale,
}: {
  request: StaffRequestDetail;
  quotation?: Quotation;
  onSaved: (request: StaffRequestDetail) => void;
  onCancel: () => void;
  onStale: (error: unknown) => void;
}) {
  const [supplier, setSupplier] = useState(
    quotation ? { id: quotation.supplier_id, name: quotation.supplier_name } : null,
  );
  const [amount, setAmount] = useState(quotation?.total_amount ?? '');
  const [currency, setCurrency] = useState(quotation?.currency ?? request.currency ?? '');
  const [currencies, setCurrencies] = useState<string[] | null>(null);
  const [errors, setErrors] = useState<FieldErrors>({});
  const [problem, setProblem] = useState<unknown>(null);
  const [pending, setPending] = useState(false);

  useEffect(() => {
    let active = true;
    api
      .currencies()
      .then((list) => active && setCurrencies(list))
      .catch(() => active && setCurrencies(null));
    return () => {
      active = false;
    };
  }, []);

  async function handleSubmit(event: FormEvent) {
    event.preventDefault();
    setPending(true);
    setErrors({});
    setProblem(null);

    // The amount goes to the API as the typed text: the server validates the decimal format,
    // and no floating-point number ever carries money.
    const input = {
      supplier_id: supplier?.id ?? null,
      total_amount: amount.trim() === '' ? null : amount.trim(),
      currency: currency === '' ? null : currency,
    };

    try {
      onSaved(
        quotation
          ? await api.updateQuotation(request.id, quotation.id, input)
          : await api.addQuotation(request.id, input),
      );
    } catch (error) {
      if (isStale(error)) {
        onStale(error);
        return;
      }
      if (error instanceof ApiError && error.status === 422) setErrors(error.errors);
      setProblem(error);
      setPending(false);
    }
  }

  const heading = quotation ? `Edit the quotation from ${quotation.supplier_name}` : 'Add a quotation';

  return (
    <form className="subform stack" onSubmit={handleSubmit} noValidate aria-label={heading}>
      <h3>{heading}</h3>
      <ProblemNotice error={problem} />

      <SupplierPicker
        id="quotation-supplier"
        value={supplier}
        onChange={setSupplier}
        errors={errors.supplier_id}
        errorId="quotation-supplier-error"
      />
      <FieldError id="quotation-supplier-error" messages={errors.supplier_id} />

      <div className="field-row">
        <div className="field">
          <label htmlFor="quotation-amount">Total amount</label>
          <input
            id="quotation-amount"
            inputMode="decimal"
            autoComplete="off"
            placeholder="2950.00"
            value={amount}
            onChange={(e) => setAmount(e.target.value)}
            {...invalidProps(errors.total_amount, 'quotation-amount-error')}
          />
          <FieldError id="quotation-amount-error" messages={errors.total_amount} />
        </div>

        <div className="field">
          <label htmlFor="quotation-currency">Currency</label>
          <select
            id="quotation-currency"
            value={currency}
            onChange={(e) => setCurrency(e.target.value)}
            {...invalidProps(errors.currency, 'quotation-currency-error')}
          >
            <option value="">Choose</option>
            {/* Keep the current value selectable even if the list could not be loaded. */}
            {(currencies ?? (currency ? [currency] : [])).map((code) => (
              <option key={code} value={code}>
                {code}
              </option>
            ))}
          </select>
          <FieldError id="quotation-currency-error" messages={errors.currency} />
        </div>
      </div>
      <p className="muted">The quotation must be in the request’s currency ({request.currency ?? 'not set'}).</p>

      <div className="actions">
        <button type="submit" className="button" disabled={pending}>
          {pending ? 'Saving…' : quotation ? 'Save quotation' : 'Add quotation'}
        </button>
        <button type="button" className="button button-secondary" onClick={onCancel} disabled={pending}>
          Cancel
        </button>
      </div>
    </form>
  );
}
