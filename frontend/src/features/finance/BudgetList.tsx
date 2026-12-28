'use client';

import Link from 'next/link';
import { useEffect, useRef, useState } from 'react';
import { flushSync } from 'react-dom';
import { usePathname, useRouter, useSearchParams } from 'next/navigation';
import { Pager } from '@/components/Pager';
import { ProblemNotice } from '@/components/ProblemNotice';
import { groupThousands } from '@/features/staff/overviewFormat';
import { api } from '@/lib/api/endpoints';
import type { Budget, PageMeta } from '@/lib/api/types';
import { BudgetForm } from './BudgetForm';
import { FiguresNote, FocusedNotice, money } from './budgetParts';

/** The last answer, and the year and page (`filter`) it belongs to. */
type Loaded = { filter: string } & (
  | { status: 'error'; error: unknown }
  | { status: 'ready'; rows: Budget[]; meta: PageMeta }
);

/** The first year budgets exist. */
const FIRST_YEAR = 2026;

// In the URL, "every year": without a year the list shows the current one.
const ALL = 'ALL';

/** A budget year is a UTC year, whatever the browser's time zone. */
const utcYear = () => new Date().getUTCFullYear();

/** The budgets of one year (or all), newest year first, and the form to add one. */
export function BudgetList() {
  const router = useRouter();
  const pathname = usePathname();
  const searchParams = useSearchParams();

  const currentYear = utcYear();
  const years = Array.from({ length: currentYear + 2 - FIRST_YEAR }, (_, index) => currentYear + 1 - index);
  const rawYear = searchParams.get('year');
  const year = rawYear === ALL ? undefined : (years.find((value) => String(value) === rawYear) ?? currentYear);
  const page = Math.max(1, Number.parseInt(searchParams.get('page') ?? '1', 10) || 1);

  const filter = `${year ?? ALL}/${page}`;

  const [loaded, setLoaded] = useState<Loaded | null>(null);
  const [attempt, setAttempt] = useState(0);
  const [adding, setAdding] = useState(false);
  const [created, setCreated] = useState<Budget | null>(null);
  const [lastFilter, setLastFilter] = useState(filter);
  const addButton = useRef<HTMLButtonElement>(null);

  // Another year or page, also by Back and Forward: the notice belongs to the list it appeared on.
  if (filter !== lastFilter) {
    setLastFilter(filter);
    setCreated(null);
  }

  // An answer for another year or page is not shown: the list is loading.
  const state = loaded?.filter === filter ? loaded : ({ status: 'loading' } as const);

  useEffect(() => {
    let active = true;

    api
      .listBudgets({ year, page })
      .then((result) => active && setLoaded({ filter, status: 'ready', rows: result.data, meta: result.meta }))
      .catch((error: unknown) => active && setLoaded({ filter, status: 'error', error }));

    return () => {
      active = false;
    };
  }, [year, page, filter, attempt]);

  function go(next: { year: string; page?: number }) {
    const params = new URLSearchParams({ year: next.year });
    if (next.page && next.page > 1) params.set('page', String(next.page));
    router.push(`${pathname}?${params}`);
  }

  return (
    <section className="stack">
      <div className="page-head">
        <h1>Budgets</h1>
        {!adding && (
          <button
            ref={addButton}
            type="button"
            className="button"
            onClick={() => {
              setCreated(null);
              setAdding(true);
            }}
          >
            Add a budget
          </button>
        )}
      </div>

      {created && (
        <FocusedNotice tone="success">
          <p>
            Budget added: {created.department.name}, {created.year}, {money(created.currency, created.amount)}.
          </p>
          <p>
            <Link href={`/finance/budgets/${created.id}`}>View budget</Link>
          </p>
        </FocusedNotice>
      )}

      {adding && (
        <BudgetForm
          years={[currentYear, currentYear + 1]}
          initialYear={year === currentYear + 1 ? year : currentYear}
          onCreated={(budget) => {
            setAdding(false);
            setCreated(budget);
            setAttempt((n) => n + 1);
          }}
          onCancel={() => {
            // The button exists again only once this is rendered.
            flushSync(() => setAdding(false));
            addButton.current?.focus();
          }}
        />
      )}

      <div className="toolbar">
        <label htmlFor="year-filter">Year</label>
        <select id="year-filter" value={year ?? ALL} onChange={(e) => go({ year: e.target.value })}>
          <option value={ALL}>All years</option>
          {years.map((value) => (
            <option key={value} value={value}>
              {value}
            </option>
          ))}
        </select>
      </div>

      {state.status === 'loading' && (
        <p className="page-status" role="status">
          Loading budgets…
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
          <p>{year ? `No budgets for ${year} yet.` : 'No budgets yet.'}</p>
        </div>
      )}

      {state.status === 'ready' && state.rows.length > 0 && (
        <>
          <section className="card stack">
            <BudgetTable rows={state.rows} />
            <FiguresNote />
          </section>
          <Pager meta={state.meta} onPage={(next) => go({ year: String(year ?? ALL), page: next })} />
        </>
      )}
    </section>
  );
}

/** Below 1080px only Department and Available stay columns; the rest moves under the department. */
function BudgetTable({ rows }: { rows: Budget[] }) {
  return (
    <table className="items-table" aria-label="Budgets">
      <thead>
        <tr>
          <th scope="col">Department</th>
          <th scope="col" className="col-wide">
            Year
          </th>
          <th scope="col" className="col-wide">
            Currency
          </th>
          <th scope="col" className="numeric col-wide">
            Allocated
          </th>
          <th scope="col" className="numeric col-wide">
            Reserved
          </th>
          <th scope="col" className="numeric col-wide">
            Approved
          </th>
          <th scope="col" className="numeric">
            Available
          </th>
        </tr>
      </thead>
      <tbody>
        {rows.map((budget) => {
          const allocated = groupThousands(budget.amount);
          const reserved = groupThousands(budget.reserved_amount);
          const approved = groupThousands(budget.approved_amount);

          return (
            <tr key={budget.id}>
              <td>
                <Link
                  href={`/finance/budgets/${budget.id}`}
                  className="budget-link"
                  aria-label={`${budget.department.name}, ${budget.year}, ${budget.currency}`}
                >
                  {budget.department.name}
                </Link>
                <p className="muted budget-meta">
                  <span>{budget.year}</span> <span>{budget.currency}</span> <span>Allocated {allocated}</span>{' '}
                  <span>Reserved {reserved}</span> <span>Approved {approved}</span>
                </p>
              </td>
              <td className="col-wide">{budget.year}</td>
              <td className="col-wide">{budget.currency}</td>
              <td className="numeric col-wide">{allocated}</td>
              <td className="numeric col-wide muted">{reserved}</td>
              <td className="numeric col-wide muted">{approved}</td>
              <td className="numeric">
                <strong className="figure-value">{groupThousands(budget.available_amount)}</strong>
              </td>
            </tr>
          );
        })}
      </tbody>
    </table>
  );
}
