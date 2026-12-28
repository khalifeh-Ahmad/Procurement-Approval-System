import { act, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { ApiError, NetworkError } from '@/lib/api/client';
import { api } from '@/lib/api/endpoints';
import type { Budget } from '@/lib/api/types';
import { budget, budgetDetail } from '@/test/fixtures';
import { navigationMock, resetNavigation, router } from '@/test/navigation';
import { BudgetList } from './BudgetList';

vi.mock('next/navigation', () => navigationMock);
vi.mock('@/lib/api/endpoints', () => ({
  api: { listBudgets: vi.fn(), listDepartments: vi.fn(), currencies: vi.fn(), createBudget: vi.fn() },
}));

const page = (rows: Budget[], meta = {}) => ({
  data: rows,
  meta: { current_page: 1, last_page: 1, per_page: 25, total: rows.length, ...meta },
});

const yearFilter = () => within(document.querySelector<HTMLElement>('.toolbar')!).getByLabelText('Year');
const optionsOf = (select: HTMLElement) =>
  within(select)
    .getAllByRole('option')
    .map((option) => option.textContent);

beforeEach(() => {
  vi.useFakeTimers({ toFake: ['Date'], now: new Date('2026-12-28T10:00:00Z') });
  resetNavigation('/finance');
  vi.mocked(api.listBudgets).mockResolvedValue(page([budget({ reserved_amount: '1250.50', available_amount: '58749.50' })]));
  vi.mocked(api.listDepartments).mockResolvedValue([
    { id: 1, name: 'Operations' },
    { id: 2, name: 'IT' },
  ]);
  vi.mocked(api.currencies).mockResolvedValue(['EUR', 'USD']);
});

afterEach(() => {
  vi.useRealTimers();
  vi.unstubAllEnvs();
});

describe('BudgetList', () => {
  it('shows each budget with its figures and a link to it', async () => {
    render(<BudgetList />);

    const table = await screen.findByRole('table', { name: 'Budgets' });
    const [, row] = within(table).getAllByRole('row');
    expect(within(row).getByRole('link', { name: 'Operations, 2027, EUR' })).toHaveAttribute('href', '/finance/budgets/7');
    expect(within(row).getAllByRole('cell').slice(1).map((cell) => cell.textContent)).toEqual([
      '2027',
      'EUR',
      '60,000.00',
      '1,250.50',
      '0.00',
      '58,749.50',
    ]);
    // The same figures under the department, for narrow screens.
    expect(within(row).getAllByRole('cell')[0]).toHaveTextContent(
      '2027 EUR Allocated 60,000.00 Reserved 1,250.50 Approved 0.00',
    );
    expect(screen.getByText(/^Available is allocated minus reserved and approved\./)).toBeInTheDocument();
  });

  it.each([
    ['the current year without a year', '', { year: 2026, page: 1 }, '2026'],
    ['the year in the URL', 'year=2027&page=2', { year: 2027, page: 2 }, '2027'],
    ['every year', 'year=ALL', { year: undefined, page: 1 }, 'ALL'],
    ['the current year for one before budgets existed', 'year=2025', { year: 2026, page: 1 }, '2026'],
    ['the current year for one too far ahead', 'year=2028', { year: 2026, page: 1 }, '2026'],
    ['the current year for text', 'year=2027abc', { year: 2026, page: 1 }, '2026'],
  ])('loads %s', async (_label, search, query, selected) => {
    resetNavigation('/finance', search);
    render(<BudgetList />);

    await waitFor(() => expect(api.listBudgets).toHaveBeenCalledWith(query));
    expect(yearFilter()).toHaveValue(selected);
    await screen.findByRole('table');
  });

  it.each([
    ['still the old year in UTC, already the new one in Berlin', 'Europe/Berlin', '2026-12-31T23:30:00Z', 2026, ['All years', '2027', '2026']],
    ['already the new year in UTC, still the old one in Los Angeles', 'America/Los_Angeles', '2027-01-01T00:30:00Z', 2027, ['All years', '2028', '2027', '2026']],
  ])('uses the UTC year: %s', async (_label, timeZone, now, year, options) => {
    vi.stubEnv('TZ', timeZone);
    vi.setSystemTime(new Date(now));
    // The boundary is real: the local year differs.
    expect(new Date().getFullYear()).not.toBe(year);
    render(<BudgetList />);

    await waitFor(() => expect(api.listBudgets).toHaveBeenCalledWith({ year, page: 1 }));
    expect(optionsOf(yearFilter())).toEqual(options);
    await screen.findByRole('table');
  });

  it('changes the year from its first page, and the page within the year', async () => {
    resetNavigation('/finance', 'year=2027&page=2');
    vi.mocked(api.listBudgets).mockResolvedValue(page([budget()], { current_page: 2, last_page: 3 }));
    render(<BudgetList />);

    await userEvent.click(await screen.findByRole('button', { name: 'Next' }));
    expect(router.push).toHaveBeenLastCalledWith('/finance?year=2027&page=3');

    await userEvent.selectOptions(yearFilter(), '2026');
    expect(router.push).toHaveBeenLastCalledWith('/finance?year=2026');

    await userEvent.selectOptions(yearFilter(), 'All years');
    expect(router.push).toHaveBeenLastCalledWith('/finance?year=ALL');
  });

  it('never shows one year under another when the URL changes', async () => {
    const answers: ((rows: Budget[]) => void)[] = [];
    vi.mocked(api.listBudgets).mockImplementation(
      () => new Promise((resolve) => answers.push((rows) => resolve(page(rows)))),
    );
    const { rerender } = render(<BudgetList />);
    const showYear = (search: string) => {
      resetNavigation('/finance', search);
      rerender(<BudgetList />);
    };

    // While 2026 is still loading: its late answer is ignored.
    showYear('year=2027');
    await act(async () => answers[0]([]));
    expect(screen.getByRole('status')).toHaveTextContent('Loading budgets…');
    expect(screen.queryByText(/^No budgets/)).not.toBeInTheDocument();

    await act(async () => answers[1]([budget()]));
    expect(screen.getByRole('link', { name: 'Operations, 2027, EUR' })).toBeInTheDocument();

    // After 2027 has loaded: its rows go at once.
    showYear('year=2026');
    expect(screen.queryByRole('table')).not.toBeInTheDocument();
    expect(screen.getByRole('status')).toHaveTextContent('Loading budgets…');

    await act(async () => answers[2]([]));
    expect(screen.getByText('No budgets for 2026 yet.')).toBeInTheDocument();
  });

  it.each([
    ['', 'No budgets for 2026 yet.'],
    ['year=ALL', 'No budgets yet.'],
  ])('says when there are none (%s)', async (search, text) => {
    resetNavigation('/finance', search);
    vi.mocked(api.listBudgets).mockResolvedValue(page([]));
    render(<BudgetList />);

    expect(screen.getByRole('status')).toHaveTextContent('Loading budgets…');
    expect(await screen.findByText(text)).toBeInTheDocument();
    expect(screen.queryByRole('table')).not.toBeInTheDocument();
  });

  it('shows a failed load and tries again', async () => {
    vi.mocked(api.listBudgets).mockRejectedValueOnce(new NetworkError());
    render(<BudgetList />);

    expect(await screen.findByRole('alert')).toHaveTextContent('Cannot reach the server.');
    await userEvent.click(screen.getByRole('button', { name: 'Try again' }));
    expect(await screen.findByRole('table')).toBeInTheDocument();
    expect(screen.queryByRole('alert')).not.toBeInTheDocument();
  });
});

describe('adding a budget', () => {
  async function openForm() {
    const { rerender } = render(<BudgetList />);
    await screen.findByRole('table');
    await userEvent.click(screen.getByRole('button', { name: 'Add a budget' }));
    return { rerender, field: within(screen.getByRole('form', { name: 'Add a budget' })) };
  }

  async function fill(field: ReturnType<typeof within>) {
    await field.findByRole('option', { name: 'Operations' });
    await userEvent.selectOptions(field.getByLabelText('Department'), 'Operations');
    await userEvent.selectOptions(field.getByLabelText('Year'), '2027');
    await userEvent.type(field.getByLabelText('Amount'), ' 50000.00 ');
    await userEvent.selectOptions(field.getByLabelText('Currency'), 'EUR');
    await userEvent.type(field.getByLabelText('Reason'), 'Plan 2027');
  }

  const submit = (field: ReturnType<typeof within>) => userEvent.click(field.getByRole('button', { name: 'Add budget' }));

  it('opens on Department and gives the focus back on Cancel', async () => {
    const { field } = await openForm();

    expect(field.getByLabelText('Department')).toHaveFocus();
    expect(field.getByLabelText('Department')).toHaveDisplayValue('Choose');
    expect(field.getByLabelText('Currency')).toHaveDisplayValue('Choose');
    expect(optionsOf(field.getByLabelText('Year'))).toEqual(['2026', '2027']);
    expect(screen.queryByRole('button', { name: 'Add a budget' })).not.toBeInTheDocument();

    await userEvent.click(field.getByRole('button', { name: 'Cancel' }));
    expect(screen.queryByRole('form')).not.toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Add a budget' })).toHaveFocus();
  });

  it.each([
    ['', '2026'],
    ['year=2027', '2027'],
    ['year=ALL', '2026'],
  ])('starts on the filtered year (%s)', async (search, year) => {
    resetNavigation('/finance', search);
    const { field } = await openForm();

    expect(field.getByLabelText('Year')).toHaveValue(year);
  });

  it('sends the typed amount as text, then says what was added and reloads the list', async () => {
    vi.mocked(api.createBudget).mockResolvedValue(budgetDetail({ id: 9, amount: '50000.00' }));
    const { field } = await openForm();
    await fill(field);
    await submit(field);

    expect(api.createBudget).toHaveBeenCalledWith({
      department_id: 1,
      year: 2027,
      currency: 'EUR',
      amount: '50000.00',
      reason: 'Plan 2027',
    });
    const notice = await screen.findByRole('status');
    expect(notice).toHaveTextContent('Budget added: Operations, 2027, EUR 50,000.00.');
    expect(notice).toHaveFocus();
    expect(within(notice).getByRole('link', { name: 'View budget' })).toHaveAttribute('href', '/finance/budgets/9');
    expect(screen.queryByRole('form')).not.toBeInTheDocument();
    await waitFor(() => expect(api.listBudgets).toHaveBeenCalledTimes(2));
    expect(api.listBudgets).toHaveBeenLastCalledWith({ year: 2026, page: 1 });
    expect(router.push).not.toHaveBeenCalled();

    // The next form starts without the old notice.
    await userEvent.click(screen.getByRole('button', { name: 'Add a budget' }));
    expect(screen.queryByRole('status')).not.toBeInTheDocument();
  });

  it('drops the notice when the year changes by Back or Forward, and keeps the rows until the reload answers', async () => {
    vi.mocked(api.createBudget).mockResolvedValue(budgetDetail({ id: 9 }));
    const { field, rerender } = await openForm();
    vi.mocked(api.listBudgets).mockReturnValue(new Promise(() => {}));
    await fill(field);
    await submit(field);
    expect(await screen.findByRole('status')).toHaveTextContent('Budget added');
    expect(screen.getByRole('table')).toBeInTheDocument();

    resetNavigation('/finance', 'year=2027');
    rerender(<BudgetList />);
    expect(screen.queryByText(/^Budget added/)).not.toBeInTheDocument();

    resetNavigation('/finance');
    rerender(<BudgetList />);
    expect(screen.queryByText(/^Budget added/)).not.toBeInTheDocument();
  });

  it('sends one budget while it is being saved', async () => {
    let save!: (created: ReturnType<typeof budgetDetail>) => void;
    vi.mocked(api.createBudget).mockReturnValue(new Promise((resolve) => (save = resolve)));
    const { field } = await openForm();
    await fill(field);
    await submit(field);

    const saving = field.getByRole('button', { name: 'Saving…' });
    expect(saving).toBeDisabled();
    expect(field.getByRole('button', { name: 'Cancel' })).toBeDisabled();
    await userEvent.click(saving);
    await userEvent.type(field.getByLabelText('Amount'), '{Enter}');
    expect(api.createBudget).toHaveBeenCalledTimes(1);

    save(budgetDetail());
    expect(await screen.findByRole('status')).toHaveTextContent('Budget added');
  });

  it('gives the focus back to the button when no field is at fault', async () => {
    vi.mocked(api.createBudget).mockRejectedValue(new NetworkError());
    const { field } = await openForm();
    await fill(field);
    await submit(field);

    expect(await field.findByRole('alert')).toHaveTextContent('Cannot reach the server.');
    expect(field.getByRole('button', { name: 'Add budget' })).toHaveFocus();
    expect(field.getByLabelText('Reason')).toHaveValue('Plan 2027');
  });

  it('sends nothing chosen as null and shows each 422 at its field', async () => {
    vi.mocked(api.createBudget).mockRejectedValue(
      new ApiError(422, 'VALIDATION_FAILED', 'The given data was invalid.', {
        department_id: ['The department field is required.'],
        year: ['The year is not open.'],
        currency: ['The currency field is required.'],
        amount: ['The amount field is required.'],
        reason: ['The reason field is required.'],
      }),
    );
    const { field } = await openForm();
    await submit(field);

    await waitFor(() => expect(field.getByLabelText('Department')).toHaveFocus());
    expect(api.createBudget).toHaveBeenCalledWith({
      department_id: null,
      year: 2026,
      currency: null,
      amount: null,
      reason: '',
    });
    await waitFor(() =>
      expect(field.getByLabelText('Department')).toHaveAccessibleDescription('The department field is required.'),
    );
    expect(field.getByLabelText('Year')).toHaveAccessibleDescription('The year is not open.');
    expect(field.getByLabelText('Currency')).toHaveAccessibleDescription('The currency field is required.');
    expect(field.getByLabelText('Amount')).toHaveAccessibleDescription('The amount field is required.');
    expect(field.getByLabelText('Reason')).toHaveAccessibleDescription('The reason field is required.');
  });

  it('links to the budget that already exists and keeps what was typed', async () => {
    vi.mocked(api.createBudget).mockRejectedValueOnce(
      new ApiError(409, 'BUDGET_EXISTS', 'This department already has a budget for that year and currency.', {}, { budget_id: 7 }),
    );
    const { field } = await openForm();
    await fill(field);
    await submit(field);

    const notice = await field.findByRole('alert');
    expect(notice).toHaveFocus();
    expect(notice).toHaveTextContent('This budget already exists');
    expect(within(notice).getByRole('link', { name: 'Open the existing budget' })).toHaveAttribute('href', '/finance/budgets/7');
    expect(field.getByLabelText('Amount')).toHaveValue(' 50000.00 ');
    expect(field.getByLabelText('Reason')).toHaveValue('Plan 2027');

    // It names what was submitted, not what is chosen since.
    await userEvent.selectOptions(field.getByLabelText('Department'), 'IT');
    await userEvent.selectOptions(field.getByLabelText('Year'), '2026');
    await userEvent.selectOptions(field.getByLabelText('Currency'), 'USD');
    expect(notice).toHaveTextContent('Operations already has a EUR budget for 2027. Nothing was saved.');
    expect(notice).not.toHaveTextContent(/request/i);
    expect(api.listBudgets).toHaveBeenCalledTimes(1);

    // Submitting the new choice works, and the old notice goes at once.
    let save!: (created: ReturnType<typeof budgetDetail>) => void;
    vi.mocked(api.createBudget).mockReturnValueOnce(new Promise((resolve) => (save = resolve)));
    await submit(field);
    expect(field.queryByRole('alert')).not.toBeInTheDocument();
    expect(api.createBudget).toHaveBeenLastCalledWith({
      department_id: 2,
      year: 2026,
      currency: 'USD',
      amount: '50000.00',
      reason: 'Plan 2027',
    });
    save(budgetDetail());
    expect(await screen.findByRole('status')).toHaveTextContent('Budget added');
  });

  it.each(['listDepartments', 'currencies'] as const)('keeps what was typed when %s fails, and tries again', async (call) => {
    vi.mocked(api[call]).mockRejectedValueOnce(new NetworkError());
    const { field } = await openForm();

    expect(await field.findByRole('alert')).toHaveTextContent('Cannot reach the server.');
    await userEvent.type(field.getByLabelText('Amount'), '50000');
    await userEvent.type(field.getByLabelText('Reason'), 'Plan 2027');
    await userEvent.click(field.getByRole('button', { name: 'Try again' }));

    expect(await field.findByRole('option', { name: 'Operations' })).toBeInTheDocument();
    expect(field.getByRole('option', { name: 'EUR' })).toBeInTheDocument();
    expect(field.queryByRole('alert')).not.toBeInTheDocument();
    expect(field.getByLabelText('Department')).toHaveFocus();
    expect(field.getByLabelText('Amount')).toHaveValue('50000');
    expect(field.getByLabelText('Reason')).toHaveValue('Plan 2027');
  });
});
