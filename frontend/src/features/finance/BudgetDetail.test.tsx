import { render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { ApiError, NetworkError } from '@/lib/api/client';
import { api } from '@/lib/api/endpoints';
import type { BudgetDetail as Budget } from '@/lib/api/types';
import { budgetDetail } from '@/test/fixtures';
import { BudgetDetail } from './BudgetDetail';

vi.mock('@/lib/api/endpoints', () => ({ api: { getBudget: vi.fn(), changeBudgetAmount: vi.fn() } }));

const region = (name: string) => within(screen.getByRole('region', { name }));
const form = () => within(screen.getByRole('form', { name: 'Change the amount' }));
const amountField = () => form().getByLabelText('New allocated amount (EUR)');
const reasonField = () => form().getByLabelText('Reason');
const submitButton = () => form().getByRole('button', { name: 'Change amount' });

/** `budget` after its amount was changed, as the API returns it. */
function changed(budget: Budget, amount: string, reason: string): Budget {
  return {
    ...budget,
    amount,
    available_amount: amount,
    changes: [
      ...budget.changes,
      { previous_amount: budget.amount, new_amount: amount, reason, changed_by: { id: 6, name: 'Finance G' }, occurred_at: '2026-12-30T08:00:00Z' },
    ],
  };
}

const conflict = () =>
  new ApiError(409, 'BUDGET_CHANGED', 'The budget amount has changed; review and retry.', {}, { current_amount: '55000.00' });

async function renderAndSubmit(amount = '70000', reason = 'New site') {
  render(<BudgetDetail id={7} />);
  await screen.findByRole('heading', { level: 1 });
  await userEvent.type(amountField(), amount);
  await userEvent.type(reasonField(), reason);
  await userEvent.click(submitButton());
}

describe('BudgetDetail', () => {
  beforeEach(() => {
    vi.mocked(api.getBudget).mockResolvedValue(budgetDetail());
  });

  it('shows the figures', async () => {
    vi.mocked(api.getBudget).mockResolvedValue(
      budgetDetail({ reserved_amount: '7500.00', approved_amount: '30000.00', available_amount: '22500.00' }),
    );
    render(<BudgetDetail id={7} />);

    expect(screen.getByRole('status')).toHaveTextContent('Loading budget…');
    expect(await screen.findByRole('heading', { level: 1, name: 'Operations · 2027 · EUR' })).toBeInTheDocument();
    expect(screen.getByRole('link', { name: '← Budgets' })).toHaveAttribute('href', '/finance?year=2027');

    const figures = region('Figures');
    expect(figures.getByText('EUR 22,500.00').parentElement).toHaveTextContent('EUR 22,500.00 available');
    expect(figures.getByText('Allocated').nextElementSibling).toHaveTextContent('EUR 60,000.00');
    expect(figures.getByText('Reserved').nextElementSibling).toHaveTextContent('EUR 7,500.00');
    expect(figures.getByText('Approved').nextElementSibling).toHaveTextContent('EUR 30,000.00');
    expect(figures.getByText(/^Available is allocated minus reserved and approved\./)).toBeInTheDocument();
  });

  it('lists the changes oldest first, with the reason as plain text', async () => {
    const budget = budgetDetail();
    budget.changes[1].reason = '<b>Two</b> more hires';
    vi.mocked(api.getBudget).mockResolvedValue(budget);
    render(<BudgetDetail id={7} />);
    await screen.findByRole('heading', { level: 1 });

    const [creation, raise, ...rest] = region('Change history').getAllByRole('listitem');
    expect(rest).toHaveLength(0);
    expect(creation).toHaveTextContent('Created with EUR 50,000.00');
    expect(creation).toHaveTextContent('by Dev Finance ·');
    expect(creation).toHaveTextContent('Reason: Plan 2027');
    expect(creation.querySelector('time')).toHaveAttribute('datetime', '2026-12-28T10:00:00Z');
    expect(raise).toHaveTextContent('EUR 50,000.00 → 60,000.00');
    expect(raise).toHaveTextContent('Reason: <b>Two</b> more hires');
  });

  it('changes the amount: typed text, the amount on screen, and the result', async () => {
    vi.mocked(api.changeBudgetAmount).mockResolvedValue(changed(budgetDetail(), '70000.00', 'New site'));
    await renderAndSubmit(' 70000 ');

    expect(api.changeBudgetAmount).toHaveBeenCalledWith(7, {
      amount: '70000',
      expected_amount: '60000.00',
      reason: 'New site',
    });
    const notice = await screen.findByRole('status');
    expect(notice).toHaveTextContent('Allocated amount changed from EUR 60,000.00 to EUR 70,000.00.');
    expect(notice).toHaveFocus();
    expect(amountField()).toHaveValue('');
    expect(reasonField()).toHaveValue('');
    expect(region('Figures').getByText('Allocated').nextElementSibling).toHaveTextContent('EUR 70,000.00');
    expect(region('Change history').getAllByRole('listitem')).toHaveLength(3);
    expect(api.getBudget).toHaveBeenCalledTimes(1);
  });

  it('shows a 422 at the amount, and clears an earlier success', async () => {
    const message = 'The amount cannot be below EUR 37500.00, which is already reserved or approved.';
    vi.mocked(api.changeBudgetAmount)
      .mockResolvedValueOnce(changed(budgetDetail(), '70000.00', 'New site'))
      .mockRejectedValueOnce(new ApiError(422, 'VALIDATION_FAILED', 'The given data was invalid.', { amount: [message] }));
    await renderAndSubmit();
    await screen.findByRole('status');

    // Blank is null, so the API reports it as a field error.
    await userEvent.click(submitButton());
    expect(api.changeBudgetAmount).toHaveBeenLastCalledWith(7, { amount: null, expected_amount: '70000.00', reason: '' });
    await waitFor(() => expect(amountField()).toHaveAccessibleDescription(message));
    expect(amountField()).toHaveFocus();
    expect(screen.queryByRole('status')).not.toBeInTheDocument();
    expect(submitButton()).toBeEnabled();
  });

  it('loads the latest figures after someone else changed the budget, and sends them next time', async () => {
    const latest = changed(budgetDetail(), '55000.00', 'Plan corrected');
    let arrive!: (budget: Budget) => void;
    vi.mocked(api.getBudget)
      .mockResolvedValueOnce(budgetDetail())
      .mockReturnValueOnce(new Promise((resolve) => (arrive = resolve)));
    vi.mocked(api.changeBudgetAmount)
      .mockRejectedValueOnce(conflict())
      .mockResolvedValueOnce(changed(latest, '70000.00', 'New site'));
    await renderAndSubmit();

    const notice = await form().findByRole('alert');
    expect(notice).toHaveFocus();
    expect(notice).toHaveTextContent('Your change was not saved');
    expect(notice).toHaveTextContent('Loading the latest figures…');
    expect(submitButton()).toBeDisabled();

    arrive(latest);
    await waitFor(() =>
      expect(notice).toHaveTextContent(
        'This budget has changed since you loaded it. The allocated amount is now EUR 55,000.00. Check your amount, then submit again.',
      ),
    );
    expect(notice).not.toHaveTextContent(/request/i);
    expect(amountField()).toHaveValue('70000');
    expect(reasonField()).toHaveValue('New site');
    expect(region('Figures').getByText('Allocated').nextElementSibling).toHaveTextContent('EUR 55,000.00');
    expect(region('Change history').getByText('Reason: Plan corrected')).toBeInTheDocument();
    // Never sent again by itself.
    expect(api.changeBudgetAmount).toHaveBeenCalledTimes(1);

    await userEvent.click(submitButton());
    expect(api.changeBudgetAmount).toHaveBeenLastCalledWith(7, {
      amount: '70000',
      expected_amount: '55000.00',
      reason: 'New site',
    });
    expect(await screen.findByRole('status')).toHaveTextContent(
      'Allocated amount changed from EUR 55,000.00 to EUR 70,000.00.',
    );
    expect(screen.queryByRole('alert')).not.toBeInTheDocument();
  });

  it('keeps the form closed to submits until the latest figures could be loaded', async () => {
    vi.mocked(api.getBudget)
      .mockResolvedValueOnce(budgetDetail())
      .mockRejectedValueOnce(new NetworkError())
      .mockResolvedValueOnce(changed(budgetDetail(), '55000.00', 'Plan corrected'));
    vi.mocked(api.changeBudgetAmount).mockRejectedValue(conflict());
    await renderAndSubmit();

    expect(await screen.findByText(/Cannot reach the server\./)).toBeInTheDocument();
    expect(screen.getByText('Your change was not saved')).toBeInTheDocument();
    expect(
      screen.getByText(
        'This budget has changed since you loaded it, and the latest figures could not be loaded. Load them before you submit again.',
      ),
    ).toBeInTheDocument();
    expect(submitButton()).toBeDisabled();
    expect(amountField()).toHaveValue('70000');

    await userEvent.click(form().getByRole('button', { name: 'Try again' }));
    expect(await screen.findByText(/The allocated amount is now EUR 55,000\.00\./)).toBeInTheDocument();
    expect(form().getByRole('alert')).toHaveFocus();
    expect(submitButton()).toBeEnabled();
    expect(amountField()).toHaveValue('70000');
    expect(reasonField()).toHaveValue('New site');
  });

  it('sends one change while it is being saved', async () => {
    let save!: (budget: Budget) => void;
    vi.mocked(api.changeBudgetAmount).mockReturnValue(new Promise((resolve) => (save = resolve)));
    await renderAndSubmit();

    const saving = form().getByRole('button', { name: 'Saving…' });
    expect(saving).toBeDisabled();
    await userEvent.click(saving);
    await userEvent.type(amountField(), '{Enter}');
    expect(api.changeBudgetAmount).toHaveBeenCalledTimes(1);

    save(changed(budgetDetail(), '70000.00', 'New site'));
    expect(await screen.findByRole('status')).toBeInTheDocument();
    expect(submitButton()).toBeEnabled();
  });

  it('keeps what was typed when the server cannot be reached, for another submit', async () => {
    vi.mocked(api.changeBudgetAmount)
      .mockRejectedValueOnce(new NetworkError())
      .mockResolvedValueOnce(changed(budgetDetail(), '70000.00', 'New site'));
    await renderAndSubmit();

    expect(await form().findByRole('alert')).toHaveTextContent('Cannot reach the server.');
    expect(amountField()).toHaveValue('70000');
    expect(reasonField()).toHaveValue('New site');
    expect(submitButton()).toHaveFocus();
    expect(api.getBudget).toHaveBeenCalledTimes(1);

    await userEvent.click(submitButton());
    expect(await screen.findByRole('status')).toBeInTheDocument();
    expect(api.changeBudgetAmount).toHaveBeenCalledTimes(2);
  });

  it('says so when the budget does not exist', async () => {
    vi.mocked(api.getBudget).mockRejectedValue(new ApiError(404, 'NOT_FOUND', 'Not found.'));
    render(<BudgetDetail id={999} />);

    const notice = await screen.findByRole('alert');
    expect(notice).toHaveTextContent('This budget does not exist.');
    expect(notice).not.toHaveTextContent(/request/i);
    expect(within(notice).getByRole('link', { name: 'Back to budgets' })).toHaveAttribute('href', '/finance');
  });

  it('tries again after a failed load', async () => {
    vi.mocked(api.getBudget).mockRejectedValueOnce(new NetworkError());
    render(<BudgetDetail id={7} />);

    await userEvent.click(await screen.findByRole('button', { name: 'Try again' }));
    expect(await screen.findByRole('heading', { level: 1 })).toBeInTheDocument();
  });
});
