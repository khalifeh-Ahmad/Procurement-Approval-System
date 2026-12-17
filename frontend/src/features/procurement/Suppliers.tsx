'use client';

import { useEffect, useState, type FormEvent } from 'react';
import { usePathname, useRouter, useSearchParams } from 'next/navigation';
import { FieldError, invalidProps, type FieldErrors } from '@/components/FieldError';
import { Pager } from '@/components/Pager';
import { ProblemNotice } from '@/components/ProblemNotice';
import { ApiError } from '@/lib/api/client';
import { api } from '@/lib/api/endpoints';
import type { PageMeta, Supplier, SupplierInput } from '@/lib/api/types';

type ListState =
  | { status: 'loading' }
  | { status: 'error'; error: unknown }
  | { status: 'ready'; rows: Supplier[]; meta: PageMeta };

/**
 * The shared supplier records: search by any part of the name, add, and edit. Editing a
 * supplier never changes existing quotations; they keep the name from when they were recorded.
 */
export function Suppliers() {
  const router = useRouter();
  const pathname = usePathname();
  const searchParams = useSearchParams();

  const search = searchParams.get('search') ?? '';
  const page = Math.max(1, Number.parseInt(searchParams.get('page') ?? '1', 10) || 1);

  const [state, setState] = useState<ListState>({ status: 'loading' });
  const [attempt, setAttempt] = useState(0);
  const [query, setQuery] = useState(search);
  const [editing, setEditing] = useState<number | null>(null);
  const [notice, setNotice] = useState<string | null>(null);

  useEffect(() => {
    let active = true;

    api
      .listSuppliers({ search, page })
      .then((result) => active && setState({ status: 'ready', rows: result.data, meta: result.meta }))
      .catch((error: unknown) => active && setState({ status: 'error', error }));

    return () => {
      active = false;
    };
  }, [search, page, attempt]);

  function go(next: { search?: string; page?: number }) {
    const params = new URLSearchParams();
    if (next.search?.trim()) params.set('search', next.search.trim());
    if (next.page && next.page > 1) params.set('page', String(next.page));
    const target = params.toString();
    setState({ status: 'loading' });
    setEditing(null);
    router.push(target ? `${pathname}?${target}` : pathname);
  }

  return (
    <section className="stack">
      <div className="page-head">
        <h1>Suppliers</h1>
      </div>

      {notice && (
        <p className="notice notice-success" role="status">
          {notice}
        </p>
      )}

      <div className="suppliers-grid">
        <SupplierForm
          heading="Add a supplier"
          submitLabel="Add supplier"
          onSave={async (input) => {
            const created = await api.createSupplier(input);
            setNotice(`Supplier “${created.name}” added.`);
            setAttempt((n) => n + 1);
          }}
          resetOnSave
        />

        <div className="stack">
          <form
            className="toolbar"
            role="search"
            onSubmit={(e) => {
              e.preventDefault();
              go({ search: query });
            }}
          >
            <label htmlFor="supplier-search">Search</label>
            <input id="supplier-search" type="search" value={query} onChange={(e) => setQuery(e.target.value)} />
            <button type="submit" className="button button-secondary">
              Search
            </button>
          </form>

          {state.status === 'loading' && (
            <p className="page-status" role="status">
              Loading suppliers…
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
              <p>{search ? `No supplier name contains “${search}”.` : 'No suppliers yet.'}</p>
            </div>
          )}

          {state.status === 'ready' && state.rows.length > 0 && (
            <>
              <ul className="request-list" aria-label="Suppliers">
                {state.rows.map((supplier) => (
                  <li key={supplier.id} className="supplier-row">
                    {editing === supplier.id ? (
                      <SupplierForm
                        heading={`Edit ${supplier.name}`}
                        submitLabel="Save supplier"
                        initial={supplier}
                        onSave={async (input) => {
                          const saved = await api.updateSupplier(supplier.id, input);
                          setEditing(null);
                          setNotice(`Supplier “${saved.name}” saved.`);
                          setState((current) =>
                            current.status === 'ready'
                              ? { ...current, rows: current.rows.map((row) => (row.id === saved.id ? saved : row)) }
                              : current,
                          );
                        }}
                        onCancel={() => setEditing(null)}
                      />
                    ) : (
                      <div className="supplier-view">
                        <div>
                          <p className="request-row-title">{supplier.name}</p>
                          <p className="muted note">{supplier.contact_details ?? 'No contact details'}</p>
                        </div>
                        <button
                          type="button"
                          className="button button-link"
                          aria-label={`Edit ${supplier.name}`}
                          onClick={() => {
                            setNotice(null);
                            setEditing(supplier.id);
                          }}
                        >
                          Edit
                        </button>
                      </div>
                    )}
                  </li>
                ))}
              </ul>
              <Pager meta={state.meta} onPage={(next) => go({ search, page: next })} />
            </>
          )}
        </div>
      </div>
    </section>
  );
}

function SupplierForm({
  heading,
  submitLabel,
  initial,
  onSave,
  onCancel,
  resetOnSave = false,
}: {
  heading: string;
  submitLabel: string;
  initial?: Supplier;
  onSave: (input: SupplierInput) => Promise<void>;
  onCancel?: () => void;
  resetOnSave?: boolean;
}) {
  const [name, setName] = useState(initial?.name ?? '');
  const [contact, setContact] = useState(initial?.contact_details ?? '');
  const [errors, setErrors] = useState<FieldErrors>({});
  const [problem, setProblem] = useState<unknown>(null);
  const [pending, setPending] = useState(false);
  const prefix = initial ? `supplier-${initial.id}` : 'new-supplier';

  async function handleSubmit(event: FormEvent) {
    event.preventDefault();
    setPending(true);
    setErrors({});
    setProblem(null);

    try {
      // Blank contact details clear them; a blank name is refused by the API.
      await onSave({ name: name.trim() === '' ? null : name, contact_details: contact.trim() === '' ? null : contact });
      if (resetOnSave) {
        setName('');
        setContact('');
      }
    } catch (error) {
      if (error instanceof ApiError && error.status === 422) setErrors(error.errors);
      setProblem(error);
    } finally {
      setPending(false);
    }
  }

  return (
    <form className={initial ? 'subform stack' : 'card stack'} onSubmit={handleSubmit} noValidate aria-label={heading}>
      <h2 className={initial ? 'visually-hidden' : undefined}>{heading}</h2>
      <ProblemNotice error={problem} />

      <div className="field">
        <label htmlFor={`${prefix}-name`}>Name</label>
        <input
          id={`${prefix}-name`}
          value={name}
          onChange={(e) => setName(e.target.value)}
          {...invalidProps(errors.name, `${prefix}-name-error`)}
        />
        <FieldError id={`${prefix}-name-error`} messages={errors.name} />
      </div>

      <div className="field">
        <label htmlFor={`${prefix}-contact`}>Contact details</label>
        <textarea
          id={`${prefix}-contact`}
          rows={2}
          value={contact}
          onChange={(e) => setContact(e.target.value)}
          {...invalidProps(errors.contact_details, `${prefix}-contact-error`)}
        />
        <FieldError id={`${prefix}-contact-error`} messages={errors.contact_details} />
      </div>

      <div className="actions">
        <button type="submit" className="button" disabled={pending}>
          {pending ? 'Saving…' : submitLabel}
        </button>
        {onCancel && (
          <button type="button" className="button button-secondary" onClick={onCancel} disabled={pending}>
            Cancel
          </button>
        )}
      </div>
    </form>
  );
}
