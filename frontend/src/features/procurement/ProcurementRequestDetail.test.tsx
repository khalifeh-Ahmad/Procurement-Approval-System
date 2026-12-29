import { act, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { ApiError } from '@/lib/api/client';
import { api } from '@/lib/api/endpoints';
import type { StaffRequestDetail } from '@/lib/api/types';
import { quotation, requestBudget, staffRequest, supplier, twoLevelRequest } from '@/test/fixtures';
import { navigationMock, resetNavigation } from '@/test/navigation';
import { ProcurementRequestDetail } from './ProcurementRequestDetail';

vi.mock('next/navigation', () => navigationMock);
vi.mock('@/lib/api/endpoints', () => ({
  api: {
    getStaffRequest: vi.fn(),
    currencies: vi.fn(),
    listSuppliers: vi.fn(),
    addQuotation: vi.fn(),
    updateQuotation: vi.fn(),
    deleteQuotation: vi.fn(),
    forward: vi.fn(),
    listManagers: vi.fn(),
    assignManager: vi.fn(),
  },
}));

const supplierA = quotation({ id: 700, supplier_id: 10, supplier_name: 'Supplier A', total_amount: '3100.00' });
const supplierB = quotation({ id: 701, supplier_id: 11, supplier_name: 'Supplier B', total_amount: '2950.00' });
const quoted = staffRequest({ quotation_revision: 2, quotations: [supplierA, supplierB] });

function forwardedFrom(request: StaffRequestDetail): StaffRequestDetail {
  return {
    ...request,
    status: 'PENDING_APPROVAL',
    allowed_actions: [],
    assigned_manager: { id: 3, name: 'Dev Manager' },
    approval: { levels: 1, current_level: 1, threshold: { amount: '10000.00', currency: 'EUR' }, second_manager: null },
    approval_policy: null,
    forwarding: {
      selected_quotation_id: 701,
      recommendation_reason: 'Lowest price, 5-day delivery',
      forwarded_by: { id: 2, name: 'Dev Procurement', role: 'PROCUREMENT' },
      forwarded_at: '2026-09-30T13:05:40Z',
    },
    history: [
      ...request.history,
      {
        event: 'FORWARDED',
        from_status: 'SUBMITTED',
        to_status: 'PENDING_APPROVAL',
        actor: { id: 2, name: 'Dev Procurement', role: 'PROCUREMENT' },
        occurred_at: '2026-09-30T13:05:40Z',
        note: null,
        approval_level: null,
        forwarding_snapshot: {
          selected_quotation_id: 701,
          supplier_name: 'Supplier B',
          total_amount: '2950.00',
          currency: 'EUR',
          recommendation_reason: 'Lowest price, 5-day delivery',
          quotation_revision: request.quotation_revision,
          assigned_manager: { id: 3, name: 'Dev Manager' },
          approval_levels: 1,
          approval_threshold: '10000.00',
          second_manager: null,
          budget: { id: 7, department: { id: 1, name: 'Operations' }, year: 2027 },
        },
        assignment: null,
        order: null,
      },
    ],
  };
}

const revision = () => screen.getByTestId('quotation-revision');
const forwardForm = () => screen.getByRole('form', { name: 'Forward to the Manager' });

describe('ProcurementRequestDetail', () => {
  beforeEach(() => {
    resetNavigation('/procurement/requests/42');
    vi.mocked(api.currencies).mockResolvedValue(['EUR', 'USD', 'GBP']);
    vi.mocked(api.listSuppliers).mockResolvedValue({
      data: [supplier({ id: 10, name: 'Supplier A' }), supplier({ id: 12, name: 'Supplier C' })],
      meta: { current_page: 1, last_page: 1, per_page: 25, total: 2 },
    });
    vi.mocked(api.listManagers).mockResolvedValue([
      { id: 3, name: 'Dev Manager' },
      { id: 4, name: 'Dev Manager Two' },
    ]);
    vi.mocked(api.assignManager).mockReset();
    vi.mocked(api.listManagers).mockClear();
    vi.mocked(api.forward).mockReset();
  });

  it('shows the submitted request with staff details, quotations as decimal strings and the revision', async () => {
    vi.mocked(api.getStaffRequest).mockResolvedValue(quoted);
    render(<ProcurementRequestDetail id={42} />);

    expect(await screen.findByRole('heading', { name: 'Laptops for new hires' })).toBeInTheDocument();
    expect(screen.getByText('Submitted', { selector: '.badge' })).toBeInTheDocument();
    expect(screen.getByRole('region', { name: 'Details' })).toHaveTextContent('Dev Employee');
    expect(screen.getByRole('cell', { name: 'Laptop' })).toBeInTheDocument();
    expect(screen.getByRole('cell', { name: '2950.00 EUR' })).toBeInTheDocument();
    expect(revision()).toHaveTextContent('Quotation revision 2');
    expect(screen.getByRole('region', { name: 'History' })).toHaveTextContent('by Dev Employee (Employee)');
  });

  it.each([
    [{ id: 1, name: 'Operations' }, 'DepartmentOperations'],
    [null, 'DepartmentNot recorded'],
  ])('shows the department %o in the details', async (department, text) => {
    vi.mocked(api.getStaffRequest).mockResolvedValue(staffRequest({ department }));
    render(<ProcurementRequestDetail id={42} />);

    expect(await screen.findByRole('region', { name: 'Details' })).toHaveTextContent(text);
  });

  it('offers no forwarding until the backend lists it (no quotations yet)', async () => {
    vi.mocked(api.getStaffRequest).mockResolvedValue(staffRequest());
    render(<ProcurementRequestDetail id={42} />);

    expect(await screen.findByText('No quotations yet.')).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Add quotation' })).toBeInTheDocument();
    expect(screen.queryByRole('form', { name: 'Forward to the Manager' })).not.toBeInTheDocument();
    expect(screen.getByText(/Add at least one quotation before forwarding/)).toBeInTheDocument();
  });

  it('adds a quotation with the amount sent as the typed decimal string, then shows the new revision', async () => {
    const empty = staffRequest();
    vi.mocked(api.getStaffRequest).mockResolvedValue(empty);
    vi.mocked(api.addQuotation).mockResolvedValue(
      staffRequest({ quotation_revision: 1, quotations: [quotation({ total_amount: '2950.50' })] }),
    );
    render(<ProcurementRequestDetail id={42} />);

    await userEvent.click(await screen.findByRole('button', { name: 'Add quotation' }));
    const form = screen.getByRole('form', { name: 'Add a quotation' });
    await within(form).findByRole('option', { name: 'Supplier A' });
    await userEvent.selectOptions(within(form).getByLabelText('Supplier'), 'Supplier A');
    await userEvent.type(within(form).getByLabelText('Total amount'), '2950.5');
    expect(within(form).getByLabelText('Currency')).toHaveValue('EUR'); // the request's currency
    await userEvent.click(within(form).getByRole('button', { name: 'Add quotation' }));

    expect(api.addQuotation).toHaveBeenCalledWith(42, { supplier_id: 10, total_amount: '2950.5', currency: 'EUR' });
    expect(await screen.findByRole('cell', { name: '2950.50 EUR' })).toBeInTheDocument();
    expect(revision()).toHaveTextContent('Quotation revision 1');
    expect(screen.queryByRole('form', { name: 'Add a quotation' })).not.toBeInTheDocument();
  });

  it('searches suppliers by name from the quotation form', async () => {
    vi.mocked(api.getStaffRequest).mockResolvedValue(staffRequest());
    render(<ProcurementRequestDetail id={42} />);

    await userEvent.click(await screen.findByRole('button', { name: 'Add quotation' }));
    await userEvent.type(screen.getByLabelText('Find supplier'), 'acme');

    await waitFor(() => expect(api.listSuppliers).toHaveBeenLastCalledWith({ search: 'acme' }));
  });

  it('shows 422 errors next to the quotation fields', async () => {
    vi.mocked(api.getStaffRequest).mockResolvedValue(staffRequest());
    vi.mocked(api.addQuotation).mockRejectedValue(
      new ApiError(422, 'CURRENCY_MISMATCH', 'The quotation currency must match the request currency.', {
        currency: ['The quotation currency must be EUR, the request currency.'],
      }),
    );
    render(<ProcurementRequestDetail id={42} />);

    await userEvent.click(await screen.findByRole('button', { name: 'Add quotation' }));
    const form = screen.getByRole('form', { name: 'Add a quotation' });
    await userEvent.click(within(form).getByRole('button', { name: 'Add quotation' }));

    expect(await within(form).findByRole('alert')).toHaveTextContent('must match the request currency');
    expect(within(form).getByLabelText('Currency')).toHaveAccessibleDescription(
      'The quotation currency must be EUR, the request currency.',
    );
  });

  it('edits a quotation, keeping its supplier selectable', async () => {
    vi.mocked(api.getStaffRequest).mockResolvedValue(quoted);
    vi.mocked(api.updateQuotation).mockResolvedValue(
      staffRequest({ quotation_revision: 3, quotations: [supplierA, { ...supplierB, total_amount: '2800.00' }] }),
    );
    render(<ProcurementRequestDetail id={42} />);

    await userEvent.click(await screen.findByRole('button', { name: 'Edit the quotation from Supplier B' }));
    const form = screen.getByRole('form', { name: 'Edit the quotation from Supplier B' });
    // Supplier B is not in the search results, but stays the selected supplier.
    expect(within(form).getByLabelText('Supplier')).toHaveDisplayValue('Supplier B');
    await userEvent.clear(within(form).getByLabelText('Total amount'));
    await userEvent.type(within(form).getByLabelText('Total amount'), '2800');
    await userEvent.click(within(form).getByRole('button', { name: 'Save quotation' }));

    expect(api.updateQuotation).toHaveBeenCalledWith(42, 701, { supplier_id: 11, total_amount: '2800', currency: 'EUR' });
    expect(await screen.findByRole('cell', { name: '2800.00 EUR' })).toBeInTheDocument();
    expect(revision()).toHaveTextContent('Quotation revision 3');
  });

  it('deletes a quotation only after confirmation', async () => {
    vi.mocked(api.getStaffRequest).mockResolvedValue(quoted);
    vi.mocked(api.deleteQuotation).mockResolvedValue(staffRequest({ quotation_revision: 3, quotations: [supplierB] }));
    render(<ProcurementRequestDetail id={42} />);

    await userEvent.click(await screen.findByRole('button', { name: 'Delete the quotation from Supplier A' }));
    expect(api.deleteQuotation).not.toHaveBeenCalled();
    await userEvent.click(screen.getByRole('button', { name: 'Confirm delete' }));

    expect(api.deleteQuotation).toHaveBeenCalledWith(42, 700);
    await waitFor(() => expect(screen.queryByRole('cell', { name: /Supplier A/ })).not.toBeInTheDocument());
    expect(revision()).toHaveTextContent('Quotation revision 3');
  });

  it('forwards with the selected quotation, the reason and the revision on screen, then shows it read-only', async () => {
    vi.mocked(api.getStaffRequest).mockResolvedValue(quoted);
    vi.mocked(api.forward).mockResolvedValue(forwardedFrom(quoted));
    render(<ProcurementRequestDetail id={42} />);

    await userEvent.click(await within(await screen.findByRole('form', { name: 'Forward to the Manager' })).findByLabelText(/Supplier B/));
    await userEvent.type(within(forwardForm()).getByLabelText('Recommendation reason'), 'Lowest price, 5-day delivery');
    const manager = within(forwardForm()).getByLabelText('Manager who decides');
    await within(manager).findByRole('option', { name: 'Dev Manager Two' });
    await userEvent.selectOptions(manager, 'Dev Manager');
    await userEvent.click(within(forwardForm()).getByRole('button', { name: 'Forward to Manager' }));

    expect(api.forward).toHaveBeenCalledWith(42, {
      selected_quotation_id: 701,
      recommendation_reason: 'Lowest price, 5-day delivery',
      expected_quotation_revision: 2,
      assigned_manager_id: 3,
      second_manager_id: null,
    });

    const summary = await screen.findByRole('region', { name: 'Forwarded to the Manager' });
    expect(summary).toHaveTextContent('Supplier B — 2950.00 EUR');
    expect(summary).toHaveTextContent('Lowest price, 5-day delivery');
    expect(summary).toHaveTextContent('Dev Procurement');
    expect(summary).toHaveTextContent(/Manager who decides\s*Dev Manager/);
    expect(screen.getByText('Pending approval', { selector: '.badge' })).toBeInTheDocument();
    expect(screen.queryByRole('form', { name: 'Forward to the Manager' })).not.toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /Edit the quotation|Delete the quotation|Add quotation/ })).not.toBeInTheDocument();
  });

  it('on QUOTATIONS_CHANGED shows the conflict, loads the latest quotations, and does not forward again by itself', async () => {
    const changed = staffRequest({
      quotation_revision: 3,
      quotations: [supplierA, supplierB, quotation({ id: 702, supplier_id: 12, supplier_name: 'Supplier C', total_amount: '2500.00' })],
    });
    vi.mocked(api.getStaffRequest).mockResolvedValueOnce(quoted).mockResolvedValueOnce(changed);
    vi.mocked(api.forward).mockRejectedValue(
      new ApiError(409, 'QUOTATIONS_CHANGED', 'Quotations changed; review and retry.', {}, { current_status: 'SUBMITTED' }),
    );
    render(<ProcurementRequestDetail id={42} />);

    await userEvent.click(await within(await screen.findByRole('form', { name: 'Forward to the Manager' })).findByLabelText(/Supplier B/));
    await userEvent.type(within(forwardForm()).getByLabelText('Recommendation reason'), 'Cheapest');
    await userEvent.click(within(forwardForm()).getByRole('button', { name: 'Forward to Manager' }));

    const alert = await screen.findByRole('alert');
    expect(alert).toHaveTextContent('This request has changed');
    expect(alert).toHaveTextContent('Quotations changed; review and retry.');

    // The latest request is loaded behind the notice: the new quotation and revision appear.
    expect(await screen.findByRole('cell', { name: /Supplier C/ })).toBeInTheDocument();
    expect(revision()).toHaveTextContent('Quotation revision 3');
    expect(api.getStaffRequest).toHaveBeenCalledTimes(2);

    // The user must choose again; the reason they typed is kept.
    expect(within(forwardForm()).getByLabelText(/Supplier B/)).not.toBeChecked();
    expect(within(forwardForm()).getByLabelText('Recommendation reason')).toHaveValue('Cheapest');
    expect(api.forward).toHaveBeenCalledTimes(1);
  });

  it('shows forwarding 422 errors next to their fields', async () => {
    vi.mocked(api.getStaffRequest).mockResolvedValue(quoted);
    vi.mocked(api.forward).mockRejectedValue(
      new ApiError(422, 'VALIDATION_FAILED', 'The given data was invalid.', {
        selected_quotation_id: ['The selected quotation id field is required.'],
        recommendation_reason: ['The recommendation reason field is required.'],
        assigned_manager_id: ['The assigned manager id field is required.'],
      }),
    );
    render(<ProcurementRequestDetail id={42} />);

    await userEvent.click(await within(await screen.findByRole('form', { name: 'Forward to the Manager' })).findByRole('button', { name: 'Forward to Manager' }));

    expect(api.forward).toHaveBeenCalledWith(42, {
      selected_quotation_id: null,
      recommendation_reason: '',
      expected_quotation_revision: 2,
      assigned_manager_id: null,
      second_manager_id: null,
    });
    expect(await within(forwardForm()).findByLabelText('Manager who decides')).toHaveAccessibleDescription(
      'The assigned manager id field is required.',
    );
    expect(await within(forwardForm()).findByLabelText('Recommendation reason')).toHaveAccessibleDescription(
      'The recommendation reason field is required.',
    );
    expect(within(forwardForm()).getByRole('group', { name: 'Recommended quotation' })).toHaveAccessibleDescription(
      'The selected quotation id field is required.',
    );
  });

  it.each([
    ['NO_BUDGET', 'There is no budget for this request.', 'Operations has no EUR budget for 2027.'],
    [
      'BUDGET_EXCEEDED',
      'The selected quotation is more than the available budget.',
      'EUR 2950.00 is more than the EUR 1000.00 available to Operations in 2027.',
    ],
  ])('on %s says why next to the quotations and keeps what was entered', async (code, summary, reason) => {
    vi.mocked(api.getStaffRequest).mockResolvedValue(quoted);
    vi.mocked(api.forward).mockRejectedValue(new ApiError(422, code, summary, { selected_quotation_id: [reason] }));
    render(<ProcurementRequestDetail id={42} />);

    await userEvent.click(await within(await screen.findByRole('form', { name: 'Forward to the Manager' })).findByLabelText(/Supplier B/));
    await userEvent.type(within(forwardForm()).getByLabelText('Recommendation reason'), 'Lowest price');
    await userEvent.selectOptions(within(forwardForm()).getByLabelText('Manager who decides'), 'Dev Manager');
    await userEvent.click(within(forwardForm()).getByRole('button', { name: 'Forward to Manager' }));

    expect(await within(forwardForm()).findByRole('alert')).toHaveTextContent(reason);
    expect(within(forwardForm()).getByRole('group', { name: 'Recommended quotation' })).toHaveAccessibleDescription(reason);
    expect(within(forwardForm()).getByLabelText(/Supplier B/)).toBeChecked();
    expect(within(forwardForm()).getByLabelText('Recommendation reason')).toHaveValue('Lowest price');
    expect(within(forwardForm()).getByLabelText('Manager who decides')).toHaveDisplayValue('Dev Manager');
    expect(api.forward).toHaveBeenCalledTimes(1);
    expect(api.getStaffRequest).toHaveBeenCalledTimes(2); // the latest figures, behind the form
  });

  describe('budget', () => {
    const MARK = 'Over available budget';
    const REASON = 'EUR 2950.00 is more than the EUR 1000.00 available to Operations in 2027.';
    const panel = () => screen.getByRole('region', { name: 'Budget' });
    const tight = (overrides: Partial<StaffRequestDetail> = {}) =>
      staffRequest({
        quotation_revision: 2,
        budget: requestBudget({ reserved_amount: '59000.00', available_amount: '1000.00' }),
        quotations: [supplierA, supplierB].map((q) => ({ ...q, fits_budget_if_selected: false })),
        ...overrides,
      });

    it('shows the figures and what forwarding will do, between the quotations and the form', async () => {
      vi.mocked(api.getStaffRequest).mockResolvedValue(quoted);
      render(<ProcurementRequestDetail id={42} />);

      const budget = within(await screen.findByRole('region', { name: 'Budget' }));
      expect(budget.getByText('Operations · 2027 · EUR')).toBeInTheDocument();
      expect(
        budget.getByText('Forwarding reserves the whole amount of the selected quotation in this budget.'),
      ).toBeInTheDocument();
      expect(budget.getByText('EUR 60,000.00', { selector: 'strong' }).parentElement).toHaveTextContent(
        'EUR 60,000.00 available',
      );
      expect(panel().previousElementSibling).toBe(screen.getByRole('region', { name: 'Quotations' }));
      expect(panel().nextElementSibling).toContainElement(forwardForm());
      expect(screen.queryByText(MARK)).not.toBeInTheDocument();
      expect(document.body).not.toHaveTextContent(/spent/i);
    });

    it('without a budget says who must create one, and marks no quotation', async () => {
      vi.mocked(api.getStaffRequest).mockResolvedValue(tight({ budget: null }));
      render(<ProcurementRequestDetail id={42} />);

      expect(await screen.findByRole('region', { name: 'Budget' })).toHaveTextContent(
        /^BudgetOperations has no EUR budget for the current year\. Finance must create one before this request can be forwarded\.$/,
      );
      expect(screen.queryByText(MARK)).not.toBeInTheDocument();
    });

    it('after forwarding says what is reserved for the request, without offering a decision', async () => {
      vi.mocked(api.getStaffRequest).mockResolvedValue(forwardedFrom(quoted));
      render(<ProcurementRequestDetail id={42} />);

      const budget = await screen.findByRole('region', { name: 'Budget' });
      expect(within(budget).getByText('EUR 2,950.00 is reserved for this request and already taken off the available amount.')).toBeInTheDocument();
      expect(budget.nextElementSibling).toBe(screen.getByRole('region', { name: 'Forwarded to the Manager' }));
    });

    it('marks a quotation that does not fit in the table and in the choice, which stays selectable', async () => {
      vi.mocked(api.getStaffRequest).mockResolvedValue(
        staffRequest({ quotation_revision: 2, quotations: [{ ...supplierA, fits_budget_if_selected: false }, supplierB] }),
      );
      render(<ProcurementRequestDetail id={42} />);

      expect(await screen.findByRole('cell', { name: `Supplier A ${MARK}` })).toBeInTheDocument();
      expect(screen.getByRole('cell', { name: 'Supplier B' })).toBeInTheDocument();
      expect(screen.getByRole('radio', { name: 'Supplier B — 2950.00 EUR' })).toBeInTheDocument();
      const choice = screen.getByRole('radio', { name: `Supplier A — 3100.00 EUR ${MARK}` });
      await userEvent.click(choice);
      expect(choice).toBeChecked();
      expect(within(forwardForm()).getByRole('button', { name: 'Forward to Manager' })).toBeEnabled();
    });

    /** Fills in the form, then forwards; the API refuses because of the budget. */
    async function forwardRefused() {
      vi.mocked(api.forward).mockRejectedValue(
        new ApiError(422, 'BUDGET_EXCEEDED', 'The selected quotation is more than the available budget.', {
          selected_quotation_id: [REASON],
        }),
      );
      render(<ProcurementRequestDetail id={42} />);
      await userEvent.click(await screen.findByRole('radio', { name: /Supplier B/ }));
      await userEvent.type(within(forwardForm()).getByLabelText('Recommendation reason'), 'Lowest price');
      await within(forwardForm()).findByRole('option', { name: 'Dev Manager' });
      await userEvent.selectOptions(within(forwardForm()).getByLabelText('Manager who decides'), 'Dev Manager');
      await userEvent.click(within(forwardForm()).getByRole('button', { name: 'Forward to Manager' }));
      await within(forwardForm()).findByRole('alert');
    }

    function expectEverythingKept() {
      expect(within(forwardForm()).getByRole('alert')).toHaveTextContent(REASON);
      expect(within(forwardForm()).getByRole('radio', { name: /Supplier B/ })).toBeChecked();
      expect(within(forwardForm()).getByLabelText('Recommendation reason')).toHaveValue('Lowest price');
      expect(within(forwardForm()).getByLabelText('Manager who decides')).toHaveDisplayValue('Dev Manager');
      expect(screen.queryByText('This request has changed')).not.toBeInTheDocument();
      expect(api.forward).toHaveBeenCalledTimes(1);
      expect(api.getStaffRequest).toHaveBeenCalledTimes(2);
    }

    it('a refused forward loads the latest figures and marks behind the form', async () => {
      vi.mocked(api.getStaffRequest).mockResolvedValueOnce(quoted).mockResolvedValueOnce(tight());
      await forwardRefused();

      await waitFor(() => expect(panel()).toHaveTextContent('EUR 1,000.00 available'));
      expect(screen.getAllByText(MARK)).toHaveLength(4); // both quotations, in the table and in the form
      expectEverythingKept();
    });

    it('keeps the screen and everything entered if the latest figures cannot be loaded', async () => {
      vi.mocked(api.getStaffRequest)
        .mockResolvedValueOnce(quoted)
        .mockRejectedValueOnce(new ApiError(500, 'SERVER_ERROR', 'Something went wrong on the server.'));
      await forwardRefused();

      await waitFor(() => expect(api.getStaffRequest).toHaveBeenCalledTimes(2));
      expect(panel()).toHaveTextContent('EUR 60,000.00 available');
      expect(screen.queryByText('Something went wrong on the server.')).not.toBeInTheDocument();
      expectEverythingKept();
    });

    it.each([
      ['the quotations changed', tight({ quotation_revision: 3 })],
      ['someone else forwarded it', { ...forwardedFrom(quoted), budget: tight().budget }],
    ])('leaves the screen as it is if meanwhile %s', async (_, latest) => {
      vi.mocked(api.getStaffRequest).mockResolvedValueOnce(quoted).mockResolvedValueOnce(latest);
      await forwardRefused();

      await waitFor(() => expect(api.getStaffRequest).toHaveBeenCalledTimes(2));
      await act(async () => {}); // the answer has arrived
      expect(revision()).toHaveTextContent('Quotation revision 2');
      expect(panel()).toHaveTextContent('EUR 60,000.00 available');
      expectEverythingKept();
    });

    it('an answer older than the screen does not bring back the older quotations', async () => {
      let load!: (request: StaffRequestDetail) => void;
      vi.mocked(api.getStaffRequest)
        .mockResolvedValueOnce(quoted)
        .mockReturnValueOnce(new Promise((resolve) => (load = resolve)));
      await forwardRefused();
      vi.mocked(api.deleteQuotation).mockResolvedValue(staffRequest({ quotation_revision: 3, quotations: [supplierB] }));
      await userEvent.click(screen.getByRole('button', { name: 'Delete the quotation from Supplier A' }));
      await userEvent.click(screen.getByRole('button', { name: 'Confirm delete' }));
      await waitFor(() => expect(revision()).toHaveTextContent('Quotation revision 3'));

      await act(async () => load(tight()));
      expect(revision()).toHaveTextContent('Quotation revision 3');
      expect(screen.queryByRole('cell', { name: /Supplier A/ })).not.toBeInTheDocument();
    });
  });

  describe('forwarding with two approvals', () => {
    const supplierC = quotation({ id: 702, supplier_id: 12, supplier_name: 'Supplier C', total_amount: '10000.00', approval_levels_if_selected: 2 });
    const mixed = staffRequest({ quotation_revision: 3, quotations: [supplierB, supplierC] });
    const first = () => within(forwardForm()).getByLabelText('First Manager');
    const second = () => within(forwardForm()).getByLabelText('Second Manager (final approval)');
    const options = (select: HTMLElement) => within(select).getAllByRole('option').map((option) => option.textContent);
    const submit = () => userEvent.click(within(forwardForm()).getByRole('button', { name: 'Forward to Manager' }));

    async function chooseTwoLevels() {
      vi.mocked(api.getStaffRequest).mockResolvedValueOnce(mixed);
      vi.mocked(api.listManagers).mockResolvedValue([
        { id: 3, name: 'Dev Manager' },
        { id: 4, name: 'Dev Manager Two' },
        { id: 5, name: 'Third Manager' },
      ]);
      render(<ProcurementRequestDetail id={42} />);
      await userEvent.click(await screen.findByRole('radio', { name: /Supplier C/ }));
      await within(first()).findByRole('option', { name: 'Third Manager' });
    }

    it('asks for two different Managers, naming the demo policy, and sends both', async () => {
      await chooseTwoLevels();
      expect(forwardForm()).toHaveTextContent('Needs two approvals: 10000.00 EUR or more (demo policy).');
      expect(api.listManagers).toHaveBeenCalledTimes(1); // one list for both

      await userEvent.selectOptions(first(), 'Dev Manager');
      expect(options(second())).toEqual(['Choose a Manager', 'Dev Manager Two', 'Third Manager']);
      await userEvent.selectOptions(second(), 'Dev Manager Two');
      expect(options(first())).toEqual(['Choose a Manager', 'Dev Manager', 'Third Manager']);

      vi.mocked(api.forward).mockResolvedValue(twoLevelRequest(1, { allowed_actions: ['assign_manager', 'assign_second_manager'] }));
      await userEvent.type(within(forwardForm()).getByLabelText('Recommendation reason'), 'Only one in stock');
      await submit();

      expect(api.forward).toHaveBeenCalledWith(42, {
        selected_quotation_id: 702,
        recommendation_reason: 'Only one in stock',
        expected_quotation_revision: 3,
        assigned_manager_id: 3,
        second_manager_id: 4,
      });
      const summary = await screen.findByRole('region', { name: 'Forwarded to the Manager' });
      expect(summary).toHaveTextContent('Two, for 10000.00 EUR or more (demo policy)');
      expect(summary).toHaveTextContent(/Level 1\s*Waiting for Dev Manager\s*Level 2\s*Next: Dev Manager Two/);
    });

    it('drops the second Manager when switching to a quotation that needs one approval', async () => {
      await chooseTwoLevels();
      await userEvent.selectOptions(first(), 'Dev Manager');
      await userEvent.selectOptions(second(), 'Dev Manager Two');

      await userEvent.click(screen.getByRole('radio', { name: /Supplier B/ }));
      expect(forwardForm()).not.toHaveTextContent('Needs two approvals');
      expect(within(forwardForm()).queryByLabelText(/Second Manager/)).not.toBeInTheDocument();
      expect(within(forwardForm()).getByLabelText('Manager who decides')).toHaveDisplayValue('Dev Manager');

      vi.mocked(api.forward).mockResolvedValue(forwardedFrom(mixed));
      await userEvent.click(screen.getByRole('radio', { name: /Supplier C/ }));
      expect(second()).toHaveValue(''); // not remembered
      await userEvent.click(screen.getByRole('radio', { name: /Supplier B/ }));
      await submit();
      expect(api.forward).toHaveBeenCalledWith(42, expect.objectContaining({ selected_quotation_id: 701, second_manager_id: null }));
    });

    it('sends a missing second Manager as null and shows the API’s message next to the field', async () => {
      await chooseTwoLevels();
      await userEvent.selectOptions(first(), 'Dev Manager');
      const message = 'A second Manager is required: the amount is at or above EUR 10000.00.';
      vi.mocked(api.forward).mockRejectedValue(
        new ApiError(422, 'VALIDATION_FAILED', 'The given data was invalid.', { second_manager_id: [message] }),
      );
      await submit();

      expect(api.forward).toHaveBeenCalledWith(42, expect.objectContaining({ assigned_manager_id: 3, second_manager_id: null }));
      await waitFor(() => expect(second()).toHaveAccessibleDescription(message));
    });

    it('after a 409 asks for a quotation again and never resends; the two Managers stay different', async () => {
      await chooseTwoLevels();
      await userEvent.selectOptions(first(), 'Dev Manager');
      await userEvent.selectOptions(second(), 'Dev Manager Two');
      vi.mocked(api.getStaffRequest).mockResolvedValue({ ...mixed, quotation_revision: 4 });
      vi.mocked(api.forward).mockRejectedValue(
        new ApiError(409, 'QUOTATIONS_CHANGED', 'Quotations changed; review and retry.', {}, { current_status: 'SUBMITTED' }),
      );
      await submit();

      expect(await screen.findByRole('alert')).toHaveTextContent('Quotations changed; review and retry.');
      await waitFor(() => expect(revision()).toHaveTextContent('Quotation revision 4'));
      expect(screen.getByRole('radio', { name: /Supplier C/ })).not.toBeChecked();
      expect(within(forwardForm()).queryByLabelText(/Second Manager/)).not.toBeInTheDocument();

      // Chosen while the second choice is hidden: it may not come back as the same Manager.
      await userEvent.selectOptions(within(forwardForm()).getByLabelText('Manager who decides'), 'Dev Manager Two');
      await userEvent.click(screen.getByRole('radio', { name: /Supplier C/ }));
      expect(second()).toHaveValue('');
      expect(options(second())).toEqual(['Choose a Manager', 'Dev Manager', 'Third Manager']);
      expect(api.forward).toHaveBeenCalledTimes(1);
    });
  });

  it('when quotations are locked by a forward elsewhere, shows the conflict and the forwarded request', async () => {
    vi.mocked(api.getStaffRequest).mockResolvedValueOnce(quoted).mockResolvedValueOnce(forwardedFrom(quoted));
    vi.mocked(api.deleteQuotation).mockRejectedValue(
      new ApiError(409, 'QUOTATIONS_LOCKED', 'Quotations are locked because the request has been forwarded.', {}, {
        current_status: 'PENDING_APPROVAL',
      }),
    );
    render(<ProcurementRequestDetail id={42} />);

    await userEvent.click(await screen.findByRole('button', { name: 'Delete the quotation from Supplier A' }));
    await userEvent.click(screen.getByRole('button', { name: 'Confirm delete' }));

    expect(await screen.findByRole('alert')).toHaveTextContent('Quotations are locked because the request has been forwarded.');
    expect(await screen.findByRole('region', { name: 'Forwarded to the Manager' })).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /Delete the quotation/ })).not.toBeInTheDocument();
  });

  describe('Manager assignment', () => {
    const pending = (overrides: Partial<StaffRequestDetail> = {}): StaffRequestDetail => ({
      ...forwardedFrom(quoted),
      allowed_actions: ['assign_manager'],
      ...overrides,
    });
    const assignmentForm = (name: string) => screen.getByRole('form', { name });

    it('changes the Manager with an internal reason, naming the Manager this screen shows', async () => {
      const request = pending();
      vi.mocked(api.getStaffRequest).mockResolvedValue(request);
      const reassigned = pending({
        assigned_manager: { id: 4, name: 'Dev Manager Two' },
        history: [
          ...request.history,
          {
            event: 'MANAGER_REASSIGNED',
            from_status: 'PENDING_APPROVAL',
            to_status: 'PENDING_APPROVAL',
            actor: { id: 2, name: 'Dev Procurement', role: 'PROCUREMENT' },
            occurred_at: '2026-10-01T08:00:00Z',
            note: null,
            approval_level: 1,
            forwarding_snapshot: null,
            assignment: {
              previous_manager: { id: 3, name: 'Dev Manager' },
              assigned_manager: { id: 4, name: 'Dev Manager Two' },
              reason: 'On leave until 3 Dec',
            },
            order: null,
          },
        ],
      });
      vi.mocked(api.assignManager).mockResolvedValue(reassigned);
      render(<ProcurementRequestDetail id={42} />);

      const panel = await screen.findByRole('region', { name: 'Responsible Manager' });
      expect(panel).toHaveTextContent('Only Dev Manager can approve or reject this request.');
      await userEvent.click(within(panel).getByRole('button', { name: 'Change Manager' }));

      const form = assignmentForm('Change the Manager');
      const select = within(form).getByLabelText('New Manager');
      await within(select).findByRole('option', { name: 'Dev Manager Two' });
      // The current Manager is not offered.
      expect(within(select).queryByRole('option', { name: 'Dev Manager' })).not.toBeInTheDocument();
      expect(within(form).getByLabelText('Reason')).toHaveAccessibleDescription(
        'Internal: shown to staff in the history, never to the requester.',
      );
      await userEvent.selectOptions(select, 'Dev Manager Two');
      await userEvent.type(within(form).getByLabelText('Reason'), 'On leave until 3 Dec');
      await userEvent.click(within(form).getByRole('button', { name: 'Change Manager' }));

      expect(api.assignManager).toHaveBeenCalledWith(42, {
        level: 1,
        assigned_manager_id: 4,
        expected_assigned_manager_id: 3,
        reason: 'On leave until 3 Dec',
      });
      await waitFor(() =>
        expect(screen.getByRole('region', { name: 'Responsible Manager' })).toHaveTextContent(
          'Only Dev Manager Two can approve or reject this request.',
        ),
      );
      expect(screen.getByRole('region', { name: 'Forwarded to the Manager' })).toHaveTextContent(
        /Dev Manager Two \(forwarded to Dev Manager\)/,
      );
      const history = screen.getByRole('region', { name: 'History' });
      expect(history).toHaveTextContent('Manager changed');
      expect(history).toHaveTextContent('Dev Manager → Dev Manager Two');
      expect(history).toHaveTextContent('Reason: On leave until 3 Dec');
    });

    it('asks for a Manager on a request forwarded before Managers were assigned', async () => {
      vi.mocked(api.getStaffRequest).mockResolvedValue(pending({ assigned_manager: null }));
      vi.mocked(api.assignManager).mockResolvedValue(pending({ assigned_manager: { id: 4, name: 'Dev Manager Two' } }));
      render(<ProcurementRequestDetail id={42} />);

      const panel = await screen.findByRole('region', { name: 'Assign a Manager' });
      expect(panel).toHaveTextContent('No one can approve or reject it until you assign a Manager.');
      const form = assignmentForm('Assign a Manager');
      await within(within(form).getByLabelText('Manager')).findByRole('option', { name: 'Dev Manager' });
      await userEvent.selectOptions(within(form).getByLabelText('Manager'), 'Dev Manager Two');
      await userEvent.type(within(form).getByLabelText('Reason'), 'Legacy request');
      await userEvent.click(within(form).getByRole('button', { name: 'Assign Manager' }));

      expect(api.assignManager).toHaveBeenCalledWith(42, {
        level: 1,
        assigned_manager_id: 4,
        expected_assigned_manager_id: null,
        reason: 'Legacy request',
      });
      expect(await screen.findByRole('region', { name: 'Responsible Manager' })).toHaveTextContent('Only Dev Manager Two');
    });

    it('on ASSIGNMENT_CHANGED shows the conflict, loads the latest assignment and does not retry', async () => {
      vi.mocked(api.getStaffRequest)
        .mockResolvedValueOnce(pending())
        .mockResolvedValueOnce(pending({ assigned_manager: { id: 4, name: 'Dev Manager Two' } }));
      vi.mocked(api.assignManager).mockRejectedValue(
        new ApiError(409, 'ASSIGNMENT_CHANGED', 'The assigned Manager has changed; review and retry.', {}, {
          current_status: 'PENDING_APPROVAL',
        }),
      );
      render(<ProcurementRequestDetail id={42} />);

      await userEvent.click(await screen.findByRole('button', { name: 'Change Manager' }));
      const form = assignmentForm('Change the Manager');
      await within(within(form).getByLabelText('New Manager')).findByRole('option', { name: 'Dev Manager Two' });
      await userEvent.selectOptions(within(form).getByLabelText('New Manager'), 'Dev Manager Two');
      await userEvent.type(within(form).getByLabelText('Reason'), 'Leave');
      await userEvent.click(within(form).getByRole('button', { name: 'Change Manager' }));

      expect(await screen.findByRole('alert')).toHaveTextContent('The assigned Manager has changed; review and retry.');
      await waitFor(() =>
        expect(screen.getByRole('region', { name: 'Responsible Manager' })).toHaveTextContent(
          'Only Dev Manager Two can approve or reject this request.',
        ),
      );
      expect(api.assignManager).toHaveBeenCalledTimes(1);
    });

    it('shows a missing reason next to the field and keeps the form', async () => {
      vi.mocked(api.getStaffRequest).mockResolvedValue(pending());
      vi.mocked(api.assignManager).mockRejectedValue(
        new ApiError(422, 'VALIDATION_FAILED', 'The given data was invalid.', { reason: ['The reason field is required.'] }),
      );
      render(<ProcurementRequestDetail id={42} />);

      await userEvent.click(await screen.findByRole('button', { name: 'Change Manager' }));
      const form = assignmentForm('Change the Manager');
      await userEvent.click(within(form).getByRole('button', { name: 'Change Manager' }));

      expect(await within(form).findByLabelText('Reason')).toHaveAccessibleDescription(/The reason field is required\./);
      expect(api.getStaffRequest).toHaveBeenCalledTimes(1);
    });

    describe('with two approval levels', () => {
      const level = (n: 1 | 2) => screen.getByRole('group', { name: `Level ${n}` });
      const third = { id: 5, name: 'Third Manager' };
      const atLevel1 = (overrides: Partial<StaffRequestDetail> = {}) =>
        twoLevelRequest(1, { allowed_actions: ['assign_manager', 'assign_second_manager'], ...overrides });
      const atLevel2 = (overrides: Partial<StaffRequestDetail> = {}) =>
        twoLevelRequest(2, { allowed_actions: ['assign_second_manager'], ...overrides });
      const withSecond = (request: StaffRequestDetail, second_manager: { id: number; name: string }) => ({
        ...request,
        approval: { ...request.approval!, second_manager },
      });

      beforeEach(() => {
        vi.mocked(api.listManagers).mockResolvedValue([{ id: 3, name: 'Dev Manager' }, { id: 4, name: 'Dev Manager Two' }, third]);
      });

      async function changeTo(n: 1 | 2, name: string, reason: string) {
        await userEvent.click(within(level(n)).getByRole('button', { name: `Change level ${n} Manager` }));
        const form = within(level(n)).getByRole('form', { name: `Change the level ${n} Manager` });
        await within(form).findByRole('option', { name });
        // Neither level's Manager is offered.
        expect(within(form).getAllByRole('option').map((o) => o.textContent)).toEqual(['Choose a Manager', 'Third Manager']);
        await userEvent.selectOptions(within(form).getByLabelText('New Manager'), name);
        await userEvent.type(within(form).getByLabelText('Reason'), reason);
        await userEvent.click(within(form).getByRole('button', { name: `Change level ${n} Manager` }));
      }

      it('changes the level-1 Manager while level 1 is waiting', async () => {
        vi.mocked(api.getStaffRequest).mockResolvedValue(atLevel1());
        vi.mocked(api.assignManager).mockResolvedValue(atLevel1({ assigned_manager: third }));
        render(<ProcurementRequestDetail id={42} />);

        const panel = await screen.findByRole('region', { name: 'Responsible Managers' });
        expect(within(panel).getByRole('group', { name: 'Level 1' })).toHaveTextContent('Waiting for Dev Manager');
        expect(within(panel).getByRole('group', { name: 'Level 2' })).toHaveTextContent('Next: Dev Manager Two');
        await changeTo(1, 'Third Manager', 'On leave');

        expect(api.assignManager).toHaveBeenCalledWith(42, {
          level: 1,
          assigned_manager_id: 5,
          expected_assigned_manager_id: 3,
          reason: 'On leave',
        });
        await waitFor(() => expect(level(1)).toHaveTextContent('Waiting for Third Manager'));
        expect(screen.queryByRole('form')).not.toBeInTheDocument();
      });

      it('changes the level-2 Manager; level 1 is read-only once it has approved', async () => {
        vi.mocked(api.getStaffRequest).mockResolvedValue(atLevel2());
        vi.mocked(api.assignManager).mockResolvedValue(withSecond(atLevel2(), third));
        render(<ProcurementRequestDetail id={42} />);

        await screen.findByRole('region', { name: 'Responsible Managers' });
        expect(level(1)).toHaveTextContent(/^Level 1\s*Approved by Dev Manager$/);
        expect(within(level(1)).queryByRole('button')).not.toBeInTheDocument();
        await changeTo(2, 'Third Manager', 'On leave');

        expect(api.assignManager).toHaveBeenCalledWith(42, {
          level: 2,
          assigned_manager_id: 5,
          expected_assigned_manager_id: 4,
          reason: 'On leave',
        });
        await waitFor(() => expect(level(2)).toHaveTextContent('Waiting for Third Manager'));
      });

      it('an open form for one level drops a choice that was just given the other level, and keeps its reason', async () => {
        vi.mocked(api.getStaffRequest).mockResolvedValue(atLevel1());
        vi.mocked(api.assignManager).mockResolvedValue(withSecond(atLevel1(), third));
        render(<ProcurementRequestDetail id={42} />);

        await screen.findByRole('region', { name: 'Responsible Managers' });
        await userEvent.click(within(level(1)).getByRole('button', { name: 'Change level 1 Manager' }));
        await within(level(1)).findByRole('option', { name: 'Third Manager' });
        await userEvent.selectOptions(within(level(1)).getByLabelText('New Manager'), 'Third Manager');
        await userEvent.type(within(level(1)).getByLabelText('Reason'), 'Away');
        await changeTo(2, 'Third Manager', 'On leave');

        await waitFor(() => expect(level(2)).toHaveTextContent('Next: Third Manager'));
        expect(within(level(1)).getByLabelText('New Manager')).toHaveValue('');
        expect(within(level(1)).getByLabelText('Reason')).toHaveValue('Away');
        await userEvent.click(within(level(1)).getByRole('button', { name: 'Change level 1 Manager' }));
        expect(api.assignManager).toHaveBeenLastCalledWith(42, expect.objectContaining({ level: 1, assigned_manager_id: null }));
      });

      it('level 1 approved meanwhile: shows the conflict and the frozen level, and does not retry', async () => {
        vi.mocked(api.getStaffRequest).mockResolvedValueOnce(atLevel1()).mockResolvedValueOnce(atLevel2());
        vi.mocked(api.assignManager).mockRejectedValue(
          new ApiError(409, 'APPROVAL_LEVEL_CHANGED', 'This request has moved to another approval level; review it before continuing.', {}, {
            current_status: 'PENDING_APPROVAL',
            current_approval_level: 2,
          }),
        );
        render(<ProcurementRequestDetail id={42} />);

        await screen.findByRole('region', { name: 'Responsible Managers' });
        await changeTo(1, 'Third Manager', 'On leave');

        expect(await screen.findByRole('alert')).toHaveTextContent('This request has moved to another approval level');
        await waitFor(() => expect(level(1)).toHaveTextContent('Approved by Dev Manager'));
        expect(screen.queryByRole('form')).not.toBeInTheDocument();
        expect(within(level(2)).getByRole('button', { name: 'Change level 2 Manager' })).toBeInTheDocument();
        expect(api.assignManager).toHaveBeenCalledTimes(1);
      });
    });

    it('offers no assignment without assign_manager in allowed_actions', async () => {
      vi.mocked(api.getStaffRequest).mockResolvedValue(pending({ allowed_actions: [] }));
      render(<ProcurementRequestDetail id={42} />);

      await screen.findByRole('region', { name: 'Forwarded to the Manager' });
      expect(screen.queryByRole('region', { name: /Responsible Managers?|Assign a Manager/ })).not.toBeInTheDocument();
    });
  });

  it('says "not found" for an unknown request', async () => {
    vi.mocked(api.getStaffRequest).mockRejectedValue(new ApiError(404, 'NOT_FOUND', 'Not found.'));
    render(<ProcurementRequestDetail id={42} />);

    const alert = await screen.findByRole('alert');
    expect(alert).toHaveTextContent('Not foundThis request does not exist.');
    expect(alert).not.toHaveTextContent('not yours');
    expect(screen.getByRole('link', { name: 'Back to requests' })).toHaveAttribute('href', '/procurement/requests');
  });
});
