'use client';

import Link from 'next/link';
import { useEffect, useRef, useState, type FormEvent } from 'react';
import { FieldError, invalidProps, type FieldErrors } from '@/components/FieldError';
import { ProblemNotice } from '@/components/ProblemNotice';
import { ApiError } from '@/lib/api/client';
import { api } from '@/lib/api/endpoints';
import type { Budget, Department } from '@/lib/api/types';
import { FocusedNotice, useFocusAfterRefusal } from './budgetParts';

/** The budget that was refused because it exists, as submitted: the fields may change afterwards. */
interface Existing {
  id: number;
  department: string;
  year: number;
  currency: string;
}

/** Adds the budget of one department, year and currency. `years` are the ones the API accepts now. */
export function BudgetForm({
  years,
  initialYear,
  onCreated,
  onCancel,
}: {
  years: number[];
  initialYear: number;
  onCreated: (budget: Budget) => void;
  onCancel: () => void;
}) {
  // As when the form opened, so the chosen year stays in the list at the turn of the year.
  const [offeredYears] = useState(years);
  const [departments, setDepartments] = useState<Department[]>([]);
  const [currencies, setCurrencies] = useState<string[]>([]);
  const [choicesProblem, setChoicesProblem] = useState<unknown>(null);
  const [attempt, setAttempt] = useState(0);

  const [departmentId, setDepartmentId] = useState('');
  const [year, setYear] = useState(initialYear);
  const [amount, setAmount] = useState('');
  const [currency, setCurrency] = useState('');
  const [reason, setReason] = useState('');
  const [errors, setErrors] = useState<FieldErrors>({});
  const [problem, setProblem] = useState<unknown>(null);
  const [existing, setExisting] = useState<Existing | null>(null);
  const [pending, setPending] = useState(false);
  const form = useFocusAfterRefusal(problem);
  const departmentSelect = useRef<HTMLSelectElement>(null);

  useEffect(() => departmentSelect.current?.focus(), []);

  useEffect(() => {
    let active = true;

    Promise.all([api.listDepartments(), api.currencies()])
      .then(([departmentList, currencyList]) => {
        if (!active) return;
        setDepartments(departmentList);
        setCurrencies(currencyList);
      })
      .catch((error: unknown) => active && setChoicesProblem(error));

    return () => {
      active = false;
    };
  }, [attempt]);

  async function handleSubmit(event: FormEvent) {
    event.preventDefault();
    setPending(true);
    setErrors({});
    setProblem(null);
    setExisting(null);

    try {
      onCreated(
        await api.createBudget({
          department_id: departmentId === '' ? null : Number(departmentId),
          year,
          currency: currency === '' ? null : currency,
          // The typed text: the API validates the decimal format, and no number ever carries money.
          amount: amount.trim() === '' ? null : amount.trim(),
          reason,
        }),
      );
    } catch (error) {
      if (error instanceof ApiError && error.code === 'BUDGET_EXISTS') {
        const department = departments.find((option) => String(option.id) === departmentId)?.name ?? '';
        setExisting({ id: Number(error.details.budget_id), department, year, currency });
      } else {
        if (error instanceof ApiError && error.status === 422) setErrors(error.errors);
        setProblem(error);
      }
      setPending(false);
    }
  }

  return (
    <form ref={form} className="card stack budget-form" onSubmit={handleSubmit} noValidate aria-label="Add a budget">
      <h2>Add a budget</h2>

      {existing && (
        <FocusedNotice tone="warning">
          <p className="notice-title">This budget already exists</p>
          <p>
            {existing.department} already has a {existing.currency} budget for {existing.year}. Nothing was saved.
          </p>
          <p>
            <Link href={`/finance/budgets/${existing.id}`}>Open the existing budget</Link>
          </p>
        </FocusedNotice>
      )}

      <ProblemNotice error={choicesProblem}>
        <button
          type="button"
          className="button button-secondary"
          onClick={() => {
            setChoicesProblem(null);
            setAttempt((n) => n + 1);
            departmentSelect.current?.focus();
          }}
        >
          Try again
        </button>
      </ProblemNotice>

      <ProblemNotice error={problem} />

      <div className="field-row">
        <div className="field">
          <label htmlFor="budget-department">Department</label>
          <select
            ref={departmentSelect}
            id="budget-department"
            value={departmentId}
            onChange={(e) => setDepartmentId(e.target.value)}
            {...invalidProps(errors.department_id, 'budget-department-error')}
          >
            <option value="">Choose</option>
            {departments.map((department) => (
              <option key={department.id} value={department.id}>
                {department.name}
              </option>
            ))}
          </select>
          <FieldError id="budget-department-error" messages={errors.department_id} />
        </div>

        <div className="field">
          <label htmlFor="budget-year">Year</label>
          <select
            id="budget-year"
            value={year}
            onChange={(e) => setYear(Number(e.target.value))}
            {...invalidProps(errors.year, 'budget-year-error')}
          >
            {offeredYears.map((value) => (
              <option key={value} value={value}>
                {value}
              </option>
            ))}
          </select>
          <FieldError id="budget-year-error" messages={errors.year} />
        </div>
      </div>

      <div className="field-row">
        <div className="field">
          <label htmlFor="budget-amount">Amount</label>
          <input
            id="budget-amount"
            inputMode="decimal"
            autoComplete="off"
            placeholder="50000.00"
            value={amount}
            onChange={(e) => setAmount(e.target.value)}
            {...invalidProps(errors.amount, 'budget-amount-error')}
          />
          <FieldError id="budget-amount-error" messages={errors.amount} />
        </div>

        <div className="field">
          <label htmlFor="budget-currency">Currency</label>
          <select
            id="budget-currency"
            value={currency}
            onChange={(e) => setCurrency(e.target.value)}
            {...invalidProps(errors.currency, 'budget-currency-error')}
          >
            <option value="">Choose</option>
            {currencies.map((code) => (
              <option key={code} value={code}>
                {code}
              </option>
            ))}
          </select>
          <FieldError id="budget-currency-error" messages={errors.currency} />
        </div>
      </div>

      <div className="field">
        <label htmlFor="budget-reason">Reason</label>
        <textarea
          id="budget-reason"
          rows={2}
          value={reason}
          onChange={(e) => setReason(e.target.value)}
          {...invalidProps(errors.reason, 'budget-reason-error')}
        />
        <FieldError id="budget-reason-error" messages={errors.reason} />
      </div>

      <div className="actions">
        <button type="submit" className="button" disabled={pending}>
          {pending ? 'Saving…' : 'Add budget'}
        </button>
        <button type="button" className="button button-secondary" onClick={onCancel} disabled={pending}>
          Cancel
        </button>
      </div>
    </form>
  );
}
