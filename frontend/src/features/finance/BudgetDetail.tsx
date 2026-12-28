'use client';

import Link from 'next/link';
import { useEffect, useState, type FormEvent } from 'react';
import { FieldError, invalidProps, type FieldErrors } from '@/components/FieldError';
import { ProblemNotice } from '@/components/ProblemNotice';
import { groupThousands } from '@/features/staff/overviewFormat';
import { ApiError } from '@/lib/api/client';
import { api } from '@/lib/api/endpoints';
import type { BudgetChange, BudgetDetail as Budget } from '@/lib/api/types';
import { formatDateTime } from '@/lib/labels';
import { FiguresNote, FocusedNotice, money, useFocusAfterRefusal } from './budgetParts';

type LoadState = { status: 'loading' } | { status: 'error'; error: unknown } | { status: 'ready'; budget: Budget };

const NOT_FOUND = 'This budget does not exist.';

/** One budget: its figures, the form that changes its amount, and every change so far. */
export function BudgetDetail({ id }: { id: number }) {
  const [state, setState] = useState<LoadState>({ status: 'loading' });
  const [attempt, setAttempt] = useState(0);
  /** The change just saved here. */
  const [saved, setSaved] = useState<BudgetChange | null>(null);

  useEffect(() => {
    let active = true;

    api
      .getBudget(id)
      .then((budget) => active && setState({ status: 'ready', budget }))
      .catch((error: unknown) => active && setState({ status: 'error', error }));

    return () => {
      active = false;
    };
  }, [id, attempt]);

  if (state.status === 'loading') {
    return (
      <p className="page-status" role="status">
        Loading budget…
      </p>
    );
  }

  if (state.status === 'error') {
    return (
      <ProblemNotice error={state.error} notFoundMessage={NOT_FOUND}>
        {state.error instanceof ApiError && state.error.status === 404 ? (
          <Link href="/finance">Back to budgets</Link>
        ) : (
          <button
            type="button"
            className="button button-secondary"
            onClick={() => {
              setState({ status: 'loading' });
              setAttempt((n) => n + 1);
            }}
          >
            Try again
          </button>
        )}
      </ProblemNotice>
    );
  }

  const { budget } = state;

  return (
    <article className="stack">
      <p className="back-link">
        <Link href={`/finance?year=${budget.year}`}>← Budgets</Link>
      </p>

      <div className="page-head detail-head">
        <div>
          <h1>
            {budget.department.name} · {budget.year} · {budget.currency}
          </h1>
          <p className="muted">
            Created {formatDateTime(budget.created_at)}
          </p>
        </div>
      </div>

      {saved?.previous_amount && (
        <FocusedNotice tone="success">
          <p>
            Allocated amount changed from {money(budget.currency, saved.previous_amount)} to{' '}
            {money(budget.currency, saved.new_amount)}.
          </p>
        </FocusedNotice>
      )}

      <div className="suppliers-grid">
        <div className="stack">
          <Figures budget={budget} />
          <AmountForm
            budget={budget}
            onSubmit={() => setSaved(null)}
            onSaved={(updated) => {
              setState({ status: 'ready', budget: updated });
              setSaved(updated.changes[updated.changes.length - 1]);
            }}
            onReloaded={(latest) => setState({ status: 'ready', budget: latest })}
          />
        </div>

        <ChangeHistory budget={budget} />
      </div>
    </article>
  );
}

function Figures({ budget }: { budget: Budget }) {
  return (
    <section className="card stack" aria-labelledby="figures-heading">
      <h2 id="figures-heading">Figures</h2>
      <p className="hero">
        <strong>{money(budget.currency, budget.available_amount)}</strong> available
      </p>
      <dl className="value-rows">
        <div>
          <dt>Allocated</dt>
          <dd>{money(budget.currency, budget.amount)}</dd>
        </div>
        <div>
          <dt>Reserved</dt>
          <dd>{money(budget.currency, budget.reserved_amount)}</dd>
        </div>
        <div>
          <dt>Approved</dt>
          <dd>{money(budget.currency, budget.approved_amount)}</dd>
        </div>
      </dl>
      <FiguresNote />
    </section>
  );
}

/** The latest figures, fetched after the budget had changed since it was loaded (409 BUDGET_CHANGED). */
type Refetch = { status: 'loading' } | { status: 'error'; error: unknown } | { status: 'ready' };

/**
 * Sets a new total. The body names the amount on screen (`expected_amount`): if it is no longer the
 * current one, nothing is saved, the latest budget is loaded behind the form, and the user submits
 * again. Who changed it is unknown: it may be this user, in another tab or by a save whose answer was lost.
 */
function AmountForm({
  budget,
  onSubmit,
  onSaved,
  onReloaded,
}: {
  budget: Budget;
  onSubmit: () => void;
  onSaved: (budget: Budget) => void;
  onReloaded: (budget: Budget) => void;
}) {
  const [amount, setAmount] = useState('');
  const [reason, setReason] = useState('');
  const [errors, setErrors] = useState<FieldErrors>({});
  const [problem, setProblem] = useState<unknown>(null);
  const [pending, setPending] = useState(false);
  const [refetch, setRefetch] = useState<Refetch | null>(null);
  const [refetches, setRefetches] = useState(0);
  const form = useFocusAfterRefusal(problem);

  async function loadLatest() {
    setRefetch({ status: 'loading' });
    setRefetches((n) => n + 1);
    try {
      onReloaded(await api.getBudget(budget.id));
      setRefetch({ status: 'ready' });
    } catch (error) {
      setRefetch({ status: 'error', error });
    }
  }

  async function handleSubmit(event: FormEvent) {
    event.preventDefault();
    onSubmit();
    setPending(true);
    setErrors({});
    setProblem(null);
    setRefetch(null);

    try {
      const updated = await api.changeBudgetAmount(budget.id, {
        // The typed text, never a number: the API validates the decimal format.
        amount: amount.trim() === '' ? null : amount.trim(),
        expected_amount: budget.amount,
        reason,
      });
      setAmount('');
      setReason('');
      onSaved(updated);
    } catch (error) {
      if (error instanceof ApiError && error.code === 'BUDGET_CHANGED') {
        void loadLatest();
      } else {
        if (error instanceof ApiError && error.status === 422) setErrors(error.errors);
        setProblem(error);
      }
    } finally {
      setPending(false);
    }
  }

  return (
    <form ref={form} className="card stack" onSubmit={handleSubmit} noValidate aria-label="Change the amount">
      <h2>Change the amount</h2>
      <p className="muted">Enter the new total, not the difference. It cannot be below reserved plus approved.</p>

      {/* Keyed: "Try again" disappears when pressed, so the notice takes the focus again. */}
      {refetch && (
        <FocusedNotice key={refetches} tone="warning">
          <p className="notice-title">Your change was not saved</p>
          {refetch.status === 'loading' && <p>Loading the latest figures…</p>}
          {refetch.status === 'ready' && (
            <p>
              This budget has changed since you loaded it. The allocated amount is now{' '}
              {money(budget.currency, budget.amount)}. Check your amount, then submit again.
            </p>
          )}
          {refetch.status === 'error' && (
            <p>
              This budget has changed since you loaded it, and the latest figures could not be loaded. Load them before
              you submit again.
            </p>
          )}
        </FocusedNotice>
      )}
      {refetch?.status === 'error' && (
        <ProblemNotice error={refetch.error} notFoundMessage={NOT_FOUND}>
          <button type="button" className="button button-secondary" onClick={loadLatest}>
            Try again
          </button>
        </ProblemNotice>
      )}
      <ProblemNotice error={problem} notFoundMessage={NOT_FOUND} />

      <div className="field">
        <label htmlFor="new-amount">New allocated amount ({budget.currency})</label>
        <input
          id="new-amount"
          inputMode="decimal"
          autoComplete="off"
          value={amount}
          onChange={(e) => setAmount(e.target.value)}
          {...invalidProps(errors.amount, 'new-amount-error')}
        />
        <FieldError id="new-amount-error" messages={errors.amount} />
      </div>

      <div className="field">
        <label htmlFor="change-reason">Reason</label>
        <textarea
          id="change-reason"
          rows={2}
          value={reason}
          onChange={(e) => setReason(e.target.value)}
          {...invalidProps(errors.reason, 'change-reason-error')}
        />
        <FieldError id="change-reason-error" messages={errors.reason} />
      </div>

      <div className="actions">
        <button type="submit" className="button" disabled={pending || (refetch !== null && refetch.status !== 'ready')}>
          {pending ? 'Saving…' : 'Change amount'}
        </button>
      </div>
    </form>
  );
}

/** Oldest first, as the API sends it. */
function ChangeHistory({ budget }: { budget: Budget }) {
  return (
    <section className="card" aria-labelledby="changes-heading">
      <h2 id="changes-heading">Change history</h2>
      <ol className="history">
        {budget.changes.map((change, index) => (
          <li key={index} className="history-entry">
            <p className="history-event">
              {change.previous_amount === null
                ? `Created with ${money(budget.currency, change.new_amount)}`
                : `${money(budget.currency, change.previous_amount)} → ${groupThousands(change.new_amount)}`}
            </p>
            <p className="muted">
              by {change.changed_by.name} · <time dateTime={change.occurred_at}>{formatDateTime(change.occurred_at)}</time>
            </p>
            {/* Plain text, never HTML. */}
            <p className="note">Reason: {change.reason}</p>
          </li>
        ))}
      </ol>
    </section>
  );
}
