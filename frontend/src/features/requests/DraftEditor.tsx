'use client';

import Link from 'next/link';
import { useEffect, useState, type FormEvent } from 'react';
import { useRouter } from 'next/navigation';
import { ProblemNotice } from '@/components/ProblemNotice';
import { ApiError } from '@/lib/api/client';
import { api } from '@/lib/api/endpoints';
import type { EmployeeRequestDetail } from '@/lib/api/types';
import { emptyForm, formFromRequest, newItem, toDraftInput, type DraftForm } from './draftForm';
import { useRequest } from './useRequest';

type Errors = Record<string, string[]>;
type Notice = { tone: 'success' | 'info'; text: string };

/** Create a new draft. Saving it moves to the edit screen of the stored draft. */
export function NewDraft() {
  const router = useRouter();

  return (
    <DraftFormView
      heading="New request"
      initial={emptyForm()}
      onSave={async (input) => {
        const created = await api.createDraft(input);
        router.replace(`/requests/${created.id}/edit?saved=1`);
        return created;
      }}
    />
  );
}

/** Edit a stored draft; only offered while the backend lists `edit` in allowed_actions. */
export function EditDraft({ id, justSaved = false }: { id: number; justSaved?: boolean }) {
  const router = useRouter();
  const { state, reload } = useRequest(id);

  if (state.status === 'loading') {
    return (
      <p className="page-status" role="status">
        Loading draft…
      </p>
    );
  }

  if (state.status === 'error') {
    return (
      <ProblemNotice error={state.error}>
        <Link href="/requests">Back to my requests</Link>
      </ProblemNotice>
    );
  }

  if (!state.request.allowed_actions.includes('edit')) {
    return (
      <div className="notice notice-info" role="alert">
        <p className="notice-title">This request can no longer be edited</p>
        <p>Only drafts can be changed.</p>
        <Link href={`/requests/${id}`}>View the request</Link>
      </div>
    );
  }

  return (
    <DraftFormView
      // Remount with the server's copy after a reload (e.g. following a 409).
      key={state.request.updated_at}
      heading="Edit draft"
      request={state.request}
      initial={formFromRequest(state.request)}
      initialNotice={justSaved ? { tone: 'success', text: 'Draft saved.' } : null}
      onSave={(input) => api.replaceDraft(id, input)}
      onSubmit={async () => {
        await api.submit(id);
        router.push(`/requests/${id}`);
      }}
      onReload={reload}
    />
  );
}

function DraftFormView({
  heading,
  request,
  initial,
  initialNotice = null,
  onSave,
  onSubmit,
  onReload,
}: {
  heading: string;
  request?: EmployeeRequestDetail;
  initial: DraftForm;
  initialNotice?: Notice | null;
  onSave: (input: ReturnType<typeof toDraftInput>['input']) => Promise<EmployeeRequestDetail>;
  onSubmit?: () => Promise<void>;
  onReload?: () => void;
}) {
  const [form, setForm] = useState<DraftForm>(initial);
  const [currencies, setCurrencies] = useState<string[] | null>(null);
  const [currencyError, setCurrencyError] = useState<unknown>(null);
  const [fieldErrors, setFieldErrors] = useState<Errors>({});
  const [problem, setProblem] = useState<unknown>(null);
  const [notice, setNotice] = useState<Notice | null>(initialNotice);
  const [pending, setPending] = useState<'save' | 'submit' | null>(null);

  useEffect(() => {
    let active = true;
    api
      .currencies()
      .then((list) => active && setCurrencies(list))
      .catch((error: unknown) => active && setCurrencyError(error));
    return () => {
      active = false;
    };
  }, []);

  function update(patch: Partial<DraftForm>, clear: string[]) {
    setForm((current) => ({ ...current, ...patch }));
    setNotice(null);
    setFieldErrors((current) => {
      const next = { ...current };
      for (const key of clear) delete next[key];
      return next;
    });
  }

  function updateItem(index: number, patch: { description?: string; quantity?: string }) {
    const field = 'description' in patch ? 'description' : 'quantity';
    update({ items: form.items.map((item, i) => (i === index ? { ...item, ...patch } : item)) }, [
      `items.${index}.${field}`,
      'items',
    ]);
  }

  /** Item rows changed position: errors keyed by index no longer point at the right row. */
  function withoutItemErrors(errors: Errors): string[] {
    return Object.keys(errors).filter((key) => key === 'items' || key.startsWith('items.'));
  }

  function showFailure(error: unknown) {
    if (error instanceof ApiError && error.status === 422) setFieldErrors(error.errors);
    setProblem(error);
  }

  async function save(): Promise<boolean> {
    const { input, errors } = toDraftInput(form);

    if (Object.keys(errors).length > 0) {
      setFieldErrors(errors);
      setProblem(null);
      return false;
    }

    try {
      const saved = await onSave(input);
      // Show what the server stored (it trims text), so item rows line up with any
      // `items.N.*` errors a following submit returns.
      setForm(formFromRequest(saved));
      return true;
    } catch (error) {
      showFailure(error);
      return false;
    }
  }

  async function handleSave(event: FormEvent) {
    event.preventDefault();
    setPending('save');
    setProblem(null);
    setFieldErrors({});
    if (await save()) setNotice({ tone: 'success', text: 'Draft saved.' });
    setPending(null);
  }

  async function handleSubmit() {
    if (!onSubmit) return;
    setPending('submit');
    setProblem(null);
    setFieldErrors({});
    setNotice(null);

    // Submit checks what is stored, so store the screen's content first.
    if (await save()) {
      try {
        await onSubmit();
        return; // navigates away
      } catch (error) {
        // The save above went through: say so, so the user knows nothing was lost.
        setNotice({ tone: 'info', text: 'Your changes were saved as a draft, but the request was not submitted.' });
        showFailure(error);
      }
    }
    setPending(null);
  }

  const error = (key: string) =>
    fieldErrors[key] ? (
      <p id={`${key}-error`} className="field-error">
        {fieldErrors[key].join(' ')}
      </p>
    ) : null;

  const describedBy = (key: string) => (fieldErrors[key] ? `${key}-error` : undefined);

  return (
    <form className="stack" onSubmit={handleSave} noValidate aria-labelledby="editor-heading">
      <p className="back-link">
        <Link href={request ? `/requests/${request.id}` : '/requests'}>← {request ? 'Back to request' : 'My requests'}</Link>
      </p>
      <h1 id="editor-heading">{heading}</h1>
      <p className="muted">A draft can be saved incomplete. Everything is checked when you submit it.</p>

      {notice && (
        <p className={`notice notice-${notice.tone}`} role="status">
          {notice.text}
        </p>
      )}
      <ProblemNotice error={problem} onReload={onReload}>
        {problem instanceof ApiError && problem.code === 'REQUEST_NOT_DRAFT' && request && (
          <p>
            <Link href={`/requests/${request.id}`}>View the request</Link>
          </p>
        )}
      </ProblemNotice>

      <div className="editor-grid">
        <div className="card stack">
          <div className="field">
            <label htmlFor="title">Title</label>
            <input
              id="title"
              value={form.title}
              onChange={(e) => update({ title: e.target.value }, ['title'])}
              aria-invalid={Boolean(fieldErrors.title)}
              aria-describedby={describedBy('title')}
            />
            {error('title')}
          </div>

          <div className="field">
            <label htmlFor="justification">Justification</label>
            <textarea
              id="justification"
              rows={4}
              value={form.justification}
              onChange={(e) => update({ justification: e.target.value }, ['justification'])}
              aria-invalid={Boolean(fieldErrors.justification)}
              aria-describedby={describedBy('justification')}
            />
            {error('justification')}
          </div>

          <div className="field">
            <label htmlFor="currency">Currency</label>
            <select
              id="currency"
              value={form.currency}
              onChange={(e) => update({ currency: e.target.value }, ['currency'])}
              aria-invalid={Boolean(fieldErrors.currency)}
              aria-describedby={describedBy('currency')}
              disabled={currencies === null && !currencyError}
            >
              <option value="">{currencies === null && !currencyError ? 'Loading…' : 'Not set'}</option>
              {/* Keep a stored value selectable even if the list could not be loaded. */}
              {(currencies ?? (form.currency ? [form.currency] : [])).map((code) => (
                <option key={code} value={code}>
                  {code}
                </option>
              ))}
            </select>
            {currencyError !== null && <p className="field-error">Could not load the currency list.</p>}
            {error('currency')}
          </div>
        </div>

        <fieldset className="card stack">
          <legend>Items</legend>
          {error('items')}
          {form.items.length === 0 && <p className="muted">No items yet.</p>}
          {form.items.map((item, index) => (
            <div className="item-row" key={item.key} role="group" aria-label={`Item ${index + 1}`}>
              <div className="field item-description">
                <label htmlFor={`${item.key}-description`}>Item {index + 1} description</label>
                <input
                  id={`${item.key}-description`}
                  value={item.description}
                  onChange={(e) => updateItem(index, { description: e.target.value })}
                  aria-invalid={Boolean(fieldErrors[`items.${index}.description`])}
                  aria-describedby={describedBy(`items.${index}.description`)}
                />
                {error(`items.${index}.description`)}
              </div>
              <div className="field item-quantity">
                <label htmlFor={`${item.key}-quantity`}>Quantity</label>
                <input
                  id={`${item.key}-quantity`}
                  inputMode="numeric"
                  value={item.quantity}
                  onChange={(e) => updateItem(index, { quantity: e.target.value })}
                  aria-invalid={Boolean(fieldErrors[`items.${index}.quantity`])}
                  aria-describedby={describedBy(`items.${index}.quantity`)}
                />
                {error(`items.${index}.quantity`)}
              </div>
              <button
                type="button"
                className="button button-link item-remove"
                onClick={() =>
                  update({ items: form.items.filter((_, i) => i !== index) }, withoutItemErrors(fieldErrors))
                }
              >
                Remove item {index + 1}
              </button>
            </div>
          ))}
          <div>
            <button
              type="button"
              className="button button-secondary"
              onClick={() => update({ items: [...form.items, newItem()] }, withoutItemErrors(fieldErrors))}
            >
              Add item
            </button>
          </div>
        </fieldset>
      </div>

      <div className="actions">
        <button type="submit" className="button button-secondary" disabled={pending !== null}>
          {pending === 'save' ? 'Saving…' : 'Save draft'}
        </button>
        {onSubmit && (
          <button type="button" className="button" onClick={handleSubmit} disabled={pending !== null}>
            {pending === 'submit' ? 'Submitting…' : 'Save and submit'}
          </button>
        )}
      </div>
    </form>
  );
}
