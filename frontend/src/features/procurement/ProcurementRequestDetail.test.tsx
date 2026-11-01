import { render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { ApiError } from '@/lib/api/client';
import { api } from '@/lib/api/endpoints';
import type { StaffRequestDetail } from '@/lib/api/types';
import { quotation, staffRequest, supplier } from '@/test/fixtures';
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
        forwarding_snapshot: {
          selected_quotation_id: 701,
          supplier_name: 'Supplier B',
          total_amount: '2950.00',
          currency: 'EUR',
          recommendation_reason: 'Lowest price, 5-day delivery',
          quotation_revision: request.quotation_revision,
        },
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
    await userEvent.click(within(forwardForm()).getByRole('button', { name: 'Forward to Manager' }));

    expect(api.forward).toHaveBeenCalledWith(42, {
      selected_quotation_id: 701,
      recommendation_reason: 'Lowest price, 5-day delivery',
      expected_quotation_revision: 2,
    });

    const summary = await screen.findByRole('region', { name: 'Forwarded to the Manager' });
    expect(summary).toHaveTextContent('Supplier B — 2950.00 EUR');
    expect(summary).toHaveTextContent('Lowest price, 5-day delivery');
    expect(summary).toHaveTextContent('Dev Procurement');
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
      }),
    );
    render(<ProcurementRequestDetail id={42} />);

    await userEvent.click(await within(await screen.findByRole('form', { name: 'Forward to the Manager' })).findByRole('button', { name: 'Forward to Manager' }));

    expect(api.forward).toHaveBeenCalledWith(42, { selected_quotation_id: null, recommendation_reason: '', expected_quotation_revision: 2 });
    expect(await within(forwardForm()).findByLabelText('Recommendation reason')).toHaveAccessibleDescription(
      'The recommendation reason field is required.',
    );
    expect(within(forwardForm()).getByRole('group', { name: 'Recommended quotation' })).toHaveAccessibleDescription(
      'The selected quotation id field is required.',
    );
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

  it('says "not found" for an unknown request', async () => {
    vi.mocked(api.getStaffRequest).mockRejectedValue(new ApiError(404, 'NOT_FOUND', 'Not found.'));
    render(<ProcurementRequestDetail id={42} />);

    const alert = await screen.findByRole('alert');
    expect(alert).toHaveTextContent('Not foundThis request does not exist.');
    expect(alert).not.toHaveTextContent('not yours');
    expect(screen.getByRole('link', { name: 'Back to requests' })).toHaveAttribute('href', '/procurement/requests');
  });
});
