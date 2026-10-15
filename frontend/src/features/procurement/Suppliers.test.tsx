import { render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { ApiError } from '@/lib/api/client';
import { api } from '@/lib/api/endpoints';
import { supplier } from '@/test/fixtures';
import { navigationMock, resetNavigation, router } from '@/test/navigation';
import { Suppliers } from './Suppliers';

vi.mock('next/navigation', () => navigationMock);
vi.mock('@/lib/api/endpoints', () => ({
  api: { listSuppliers: vi.fn(), createSupplier: vi.fn(), updateSupplier: vi.fn() },
}));

const page = (rows: ReturnType<typeof supplier>[]) => ({
  data: rows,
  meta: { current_page: 1, last_page: 1, per_page: 25, total: rows.length },
});

describe('Suppliers', () => {
  beforeEach(() => {
    resetNavigation('/procurement/suppliers');
    vi.mocked(api.listSuppliers).mockResolvedValue(
      page([supplier({ id: 10, name: 'Acme Office', contact_details: 'sales@acme.test' }), supplier({ id: 11, name: 'Beta Desks' })]),
    );
  });

  it('lists suppliers and searches by name through the URL', async () => {
    render(<Suppliers />);

    expect(await screen.findByText('Acme Office')).toBeInTheDocument();
    expect(screen.getByText('sales@acme.test')).toBeInTheDocument();

    await userEvent.type(screen.getByRole('searchbox', { name: 'Search' }), ' acme ');
    await userEvent.click(screen.getByRole('button', { name: 'Search' }));
    expect(router.push).toHaveBeenCalledWith('/procurement/suppliers?search=acme');
  });

  it('reads the search from the URL', async () => {
    resetNavigation('/procurement/suppliers', 'search=desk');
    render(<Suppliers />);

    await waitFor(() => expect(api.listSuppliers).toHaveBeenCalledWith({ search: 'desk', page: 1 }));
  });

  it('adds a supplier and reloads the list', async () => {
    vi.mocked(api.createSupplier).mockResolvedValue(supplier({ id: 12, name: 'Gamma IT' }));
    render(<Suppliers />);
    await screen.findByText('Acme Office');

    const form = screen.getByRole('form', { name: 'Add a supplier' });
    await userEvent.type(within(form).getByLabelText('Name'), 'Gamma IT');
    await userEvent.click(within(form).getByRole('button', { name: 'Add supplier' }));

    expect(api.createSupplier).toHaveBeenCalledWith({ name: 'Gamma IT', contact_details: null });
    expect(await screen.findByRole('status')).toHaveTextContent('Supplier “Gamma IT” added.');
    expect(within(form).getByLabelText('Name')).toHaveValue('');
    expect(api.listSuppliers).toHaveBeenCalledTimes(2);
  });

  it('shows a 422 next to the name', async () => {
    vi.mocked(api.createSupplier).mockRejectedValue(
      new ApiError(422, 'VALIDATION_FAILED', 'The given data was invalid.', { name: ['The name field is required.'] }),
    );
    render(<Suppliers />);
    await screen.findByText('Acme Office');

    const form = screen.getByRole('form', { name: 'Add a supplier' });
    await userEvent.click(within(form).getByRole('button', { name: 'Add supplier' }));

    expect(await within(form).findByLabelText('Name')).toHaveAccessibleDescription('The name field is required.');
  });

  it('edits a supplier in place', async () => {
    vi.mocked(api.updateSupplier).mockResolvedValue(
      supplier({ id: 10, name: 'Acme Office GmbH', contact_details: 'sales@acme.test' }),
    );
    render(<Suppliers />);

    await userEvent.click(await screen.findByRole('button', { name: 'Edit Acme Office' }));
    const form = screen.getByRole('form', { name: 'Edit Acme Office' });
    expect(within(form).getByLabelText('Contact details')).toHaveValue('sales@acme.test');
    await userEvent.type(within(form).getByLabelText('Name'), ' GmbH');
    await userEvent.click(within(form).getByRole('button', { name: 'Save supplier' }));

    expect(api.updateSupplier).toHaveBeenCalledWith(10, { name: 'Acme Office GmbH', contact_details: 'sales@acme.test' });
    expect(await screen.findByText('Acme Office GmbH')).toBeInTheDocument();
    expect(screen.queryByRole('form', { name: 'Edit Acme Office' })).not.toBeInTheDocument();
  });
});
