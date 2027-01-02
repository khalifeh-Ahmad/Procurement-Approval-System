import type { Quotation, StaffRequestDetail } from '@/lib/api/types';
import { BudgetFigures, money } from '@/features/finance/budgetParts';

/**
 * The budget of a request, read-only, and what this request has to do with its figures. Every figure and
 * the answer to "does it fit" come from the API: nothing is calculated here.
 */
export function BudgetPanel({ request }: { request: StaffRequestDetail }) {
  const { budget } = request;

  return (
    <section className="card stack" aria-labelledby="budget-heading">
      <h2 id="budget-heading">Budget</h2>
      {budget ? (
        <>
          <p className="muted">
            {budget.department.name} · {budget.year} · {budget.currency}
          </p>
          <p>{describeEffect(request)}</p>
          <BudgetFigures budget={budget} />
        </>
      ) : request.status === 'SUBMITTED' ? (
        <p className="notice notice-warning">
          {request.department?.name} has no {request.currency} budget for the current year. Finance must create one
          before this request can be forwarded.
        </p>
      ) : (
        <p className="muted">
          This request was forwarded before budgets were used, so it is not part of any budget.
        </p>
      )}
    </section>
  );
}

/** What forwarding will do, or did, to the budget. The amount is the copy taken at forwarding. */
function describeEffect({ status, order, history, approval, allowed_actions }: StaffRequestDetail): string {
  const forwarded = history.find((entry) => entry.event === 'FORWARDED')?.forwarding_snapshot;
  if (!forwarded) return 'Forwarding reserves the whole amount of the selected quotation in this budget.';

  const amount = money(forwarded.currency, forwarded.total_amount);
  if (status === 'APPROVED' && order?.status === 'CANCELLED') {
    return `${amount} was released when the cancellation of its order was confirmed. The figures no longer include it.`;
  }
  if (status === 'APPROVED') return `${amount} is approved for this request and already taken off the available amount.`;
  if (status === 'REJECTED') {
    return `${amount} was released when this request was rejected. The figures no longer include it.`;
  }

  const reserved = `${amount} is reserved for this request and already taken off the available amount.`;
  if (!allowed_actions.includes('approve') && !allowed_actions.includes('reject')) return reserved;

  return approval?.levels === 2 && approval.current_level === 1
    ? `${reserved} Approving keeps the reservation and passes the request on. Rejecting releases it.`
    : `${reserved} Approving keeps it as an approved commitment. Rejecting releases it.`;
}

/**
 * Marks a quotation the budget does not cover now. Only a hint: the API decides when forwarding. Without a
 * budget nothing is marked, because the panel already says why no quotation can be forwarded.
 */
export function OverBudgetBadge({ request, quotation }: { request: StaffRequestDetail; quotation: Quotation }) {
  if (request.budget === null || quotation.fits_budget_if_selected !== false) return null;

  return (
    <>
      {' '}
      <span className="badge badge-over">Over available budget</span>
    </>
  );
}
