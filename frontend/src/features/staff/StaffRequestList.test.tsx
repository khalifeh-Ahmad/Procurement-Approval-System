import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { api } from '@/lib/api/endpoints';
import type { StaffRequestSummary } from '@/lib/api/types';
import { navigationMock, resetNavigation, router } from '@/test/navigation';
import { StaffRequestList } from './StaffRequestList';

vi.mock('next/navigation', () => navigationMock);
vi.mock('@/lib/api/endpoints', () => ({ api: { listStaffRequests: vi.fn() } }));

const row: StaffRequestSummary = {
  id: 100,
  title: 'Monitors',
  status: 'PENDING_APPROVAL',
  currency: 'EUR',
  owner: { id: 1, name: 'Dev Employee' },
  assigned_manager: { id: 3, name: 'Dev Manager' },
  approval: { levels: 1, current_level: 1, second_manager: null },
  created_at: '2026-09-28T08:00:00Z',
  updated_at: '2026-09-30T13:05:40Z',
};

// As on /manager/requests: requests awaiting the caller's decision first.
const manager = (
  <StaffRequestList
    basePath="/manager/requests"
    defaultStatus="PENDING_APPROVAL"
    assignedFilters={['actionable', 'approver', 'me', 'none']}
    defaultAssigned="me"
  />
);

describe('StaffRequestList', () => {
  beforeEach(() => {
    vi.mocked(api.listStaffRequests).mockResolvedValue({
      data: [row],
      meta: { current_page: 1, last_page: 1, per_page: 25, total: 1 },
    });
  });

  it('starts the Manager on the requests awaiting their decision, linking to the Manager screens', async () => {
    resetNavigation('/manager/requests');
    render(manager);

    expect(await screen.findByRole('link', { name: /Monitors/ })).toHaveAttribute('href', '/manager/requests/100');
    expect(api.listStaffRequests).toHaveBeenCalledWith({ actionable_for: 'me', page: 1 });
    expect(screen.getByLabelText('Status')).toHaveDisplayValue('Pending approval');
    expect(screen.getByLabelText('Manager')).toHaveDisplayValue('Awaiting my decision');
    expect(screen.getByRole('link', { name: /Monitors/ })).toHaveTextContent('Dev Employee');
    expect(screen.getByRole('link', { name: /Monitors/ })).toHaveTextContent('Manager: Dev Manager');
  });

  it('switches to "Assigned to me (any level)" when another status is chosen, so "All" shows past requests too', async () => {
    resetNavigation('/manager/requests');
    render(manager);
    await screen.findByRole('link', { name: /Monitors/ });

    await userEvent.selectOptions(screen.getByLabelText('Status'), 'All');
    expect(router.push).toHaveBeenCalledWith('/manager/requests?status=ALL&assigned=approver');
    await userEvent.selectOptions(screen.getByLabelText('Status'), 'Approved');
    expect(router.push).toHaveBeenLastCalledWith('/manager/requests?status=APPROVED&assigned=approver');
  });

  it('keeps the meaning of links that name a status but no Manager: assigned to me', async () => {
    resetNavigation('/manager/requests', 'status=PENDING_APPROVAL');
    render(manager);
    await screen.findByRole('link', { name: /Monitors/ });

    expect(api.listStaffRequests).toHaveBeenCalledWith({ status: 'PENDING_APPROVAL', assigned_to: 'me', page: 1 });
    expect(screen.getByLabelText('Manager')).toHaveDisplayValue('Assigned to me');

    await userEvent.selectOptions(screen.getByLabelText('Manager'), 'Awaiting my decision');
    expect(router.push).toHaveBeenCalledWith('/manager/requests?assigned=actionable');
  });

  it('reads "awaiting my decision" from the URL, always as pending, and keeps it while paging', async () => {
    resetNavigation('/manager/requests', 'assigned=actionable&status=APPROVED&page=2');
    vi.mocked(api.listStaffRequests).mockResolvedValue({
      data: [row],
      meta: { current_page: 2, last_page: 3, per_page: 25, total: 60 },
    });
    render(manager);
    await screen.findByRole('link', { name: /Monitors/ });

    expect(api.listStaffRequests).toHaveBeenCalledWith({ actionable_for: 'me', page: 2 });
    expect(screen.getByLabelText('Status')).toHaveDisplayValue('Pending approval');
    await userEvent.click(screen.getByRole('button', { name: 'Next' }));
    expect(router.push).toHaveBeenCalledWith('/manager/requests?assigned=actionable&page=3');
  });

  it('says so when nothing awaits this Manager', async () => {
    resetNavigation('/manager/requests');
    vi.mocked(api.listStaffRequests).mockResolvedValue({
      data: [],
      meta: { current_page: 1, last_page: 1, per_page: 25, total: 0 },
    });
    render(manager);

    expect(await screen.findByText('No requests are awaiting your decision.')).toBeInTheDocument();
  });

  it('names the Manager of the current level on a pending two-level request', async () => {
    resetNavigation('/procurement/requests');
    const second = { id: 4, name: 'Dev Manager Two' };
    const twoLevels = (id: number, current_level: 1 | 2): StaffRequestSummary => ({
      ...row,
      id,
      approval: { levels: 2, current_level, second_manager: second },
    });
    vi.mocked(api.listStaffRequests).mockResolvedValue({
      data: [twoLevels(1, 1), twoLevels(2, 2), { ...twoLevels(3, 2), status: 'APPROVED' }],
      meta: { current_page: 1, last_page: 1, per_page: 25, total: 3 },
    });
    render(<StaffRequestList basePath="/procurement/requests" assignedFilters={['none']} />);

    const rows = await screen.findAllByRole('link', { name: /Monitors/ });
    expect(rows[0]).toHaveTextContent('Manager: Dev Manager, approval 1 of 2 ·');
    expect(rows[1]).toHaveTextContent('Manager: Dev Manager Two, approval 2 of 2 ·');
    // Decided at level 2: the Manager who decided, not the one who gave the first approval.
    expect(rows[2]).toHaveTextContent('Manager: Dev Manager Two (decided) ·');
    expect(rows[2]).not.toHaveTextContent('of 2');
  });

  it('tells a Manager on “Assigned to me” where their second approvals are', async () => {
    resetNavigation('/manager/requests', 'status=ALL&assigned=me');
    vi.mocked(api.listStaffRequests).mockResolvedValue({
      data: [],
      meta: { current_page: 1, last_page: 1, per_page: 25, total: 0 },
    });
    render(manager);

    expect(await screen.findByText('No requests are assigned to you.')).toBeInTheDocument();
    expect(
      screen.getByText('Requests where you give the second approval are listed under “Assigned to me (any level)”.'),
    ).toBeInTheDocument();
  });

  it('lists what is assigned to the Manager at either level, and keeps the filter with another status or page', async () => {
    resetNavigation('/manager/requests', 'status=APPROVED&assigned=approver');
    vi.mocked(api.listStaffRequests).mockResolvedValue({
      data: [{ ...row, status: 'APPROVED', approval: { levels: 2, current_level: 2, second_manager: { id: 4, name: 'Dev Manager Two' } } }],
      meta: { current_page: 1, last_page: 2, per_page: 25, total: 30 },
    });
    render(manager);

    expect(await screen.findByRole('link', { name: /Monitors/ })).toHaveTextContent('Dev Manager Two (decided)');
    expect(api.listStaffRequests).toHaveBeenCalledWith({ status: 'APPROVED', approver: 'me', page: 1 });
    expect(screen.getByLabelText('Manager')).toHaveDisplayValue('Assigned to me (any level)');
    expect(screen.queryByText(/second approval are listed under/)).not.toBeInTheDocument();

    await userEvent.click(screen.getByRole('button', { name: 'Next' }));
    expect(router.push).toHaveBeenLastCalledWith('/manager/requests?status=APPROVED&assigned=approver&page=2');
    await userEvent.selectOptions(screen.getByLabelText('Status'), 'Rejected');
    expect(router.push).toHaveBeenLastCalledWith('/manager/requests?status=REJECTED&assigned=approver');
  });

  it('offers "Assigned to me (any level)" from the inbox, and says so when it is empty', async () => {
    resetNavigation('/manager/requests');
    const { unmount } = render(manager);
    await screen.findByRole('link', { name: /Monitors/ });
    await userEvent.selectOptions(screen.getByLabelText('Manager'), 'Assigned to me (any level)');
    expect(router.push).toHaveBeenCalledWith('/manager/requests?status=PENDING_APPROVAL&assigned=approver');
    unmount();

    resetNavigation('/manager/requests', 'status=REJECTED&assigned=approver');
    vi.mocked(api.listStaffRequests).mockResolvedValue({
      data: [],
      meta: { current_page: 1, last_page: 1, per_page: 25, total: 0 },
    });
    render(manager);
    expect(await screen.findByText('No requests assigned to you with status “Rejected”.')).toBeInTheDocument();
  });

  it("lets the Manager see every Manager's requests, read-only", async () => {
    resetNavigation('/manager/requests');
    render(manager);
    await screen.findByRole('link', { name: /Monitors/ });

    await userEvent.selectOptions(screen.getByLabelText('Manager'), 'Any Manager');
    expect(router.push).toHaveBeenCalledWith('/manager/requests?status=PENDING_APPROVAL&assigned=ALL');
  });

  it('reads "any Manager" from the URL without sending a filter', async () => {
    resetNavigation('/manager/requests', 'assigned=ALL');
    render(manager);

    await screen.findByRole('link', { name: /Monitors/ });
    expect(api.listStaffRequests).toHaveBeenCalledWith({ status: 'PENDING_APPROVAL', page: 1 });
    expect(screen.getByLabelText('Manager')).toHaveValue('');
  });

  it('reads "every status" from the URL without sending it to the API', async () => {
    resetNavigation('/manager/requests', 'status=ALL');
    render(manager);

    await screen.findByRole('link', { name: /Monitors/ });
    expect(api.listStaffRequests).toHaveBeenCalledWith({ status: undefined, assigned_to: 'me', page: 1 });
    expect(screen.getByLabelText('Status')).toHaveValue('');
  });

  it('shows every status by default for Procurement', async () => {
    resetNavigation('/procurement/requests');
    render(<StaffRequestList basePath="/procurement/requests" />);

    expect(await screen.findByRole('link', { name: /Monitors/ })).toHaveAttribute('href', '/procurement/requests/100');
    expect(api.listStaffRequests).toHaveBeenCalledWith({ status: undefined, page: 1 });
  });

  it('lets Procurement list the requests that have no Manager', async () => {
    resetNavigation('/procurement/requests', 'status=PENDING_APPROVAL&assigned=none');
    vi.mocked(api.listStaffRequests).mockResolvedValue({
      data: [{ ...row, assigned_manager: null }],
      meta: { current_page: 1, last_page: 1, per_page: 25, total: 1 },
    });
    render(<StaffRequestList basePath="/procurement/requests" assignedFilters={['none']} />);

    expect(await screen.findByRole('link', { name: /Monitors/ })).toHaveTextContent('Manager: not assigned');
    expect(api.listStaffRequests).toHaveBeenCalledWith({ status: 'PENDING_APPROVAL', assigned_to: 'none', page: 1 });
    // "me" is not a Procurement filter, even if the URL says so.
    expect(screen.queryByRole('option', { name: /Assigned to me/ })).not.toBeInTheDocument();
    expect(screen.queryByRole('option', { name: 'Awaiting my decision' })).not.toBeInTheDocument();
  });
});
