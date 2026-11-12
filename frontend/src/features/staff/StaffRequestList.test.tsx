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
  created_at: '2026-09-28T08:00:00Z',
  updated_at: '2026-09-30T13:05:40Z',
};

describe('StaffRequestList', () => {
  beforeEach(() => {
    vi.mocked(api.listStaffRequests).mockResolvedValue({
      data: [row],
      meta: { current_page: 1, last_page: 1, per_page: 25, total: 1 },
    });
  });

  it('starts the Manager on the requests awaiting a decision, linking to the Manager screens', async () => {
    resetNavigation('/manager/requests');
    render(<StaffRequestList basePath="/manager/requests" defaultStatus="PENDING_APPROVAL" />);

    expect(await screen.findByRole('link', { name: /Monitors/ })).toHaveAttribute('href', '/manager/requests/100');
    expect(api.listStaffRequests).toHaveBeenCalledWith({ status: 'PENDING_APPROVAL', page: 1 });
    expect(screen.getByLabelText('Status')).toHaveValue('PENDING_APPROVAL');
    expect(screen.getByRole('link', { name: /Monitors/ })).toHaveTextContent('Dev Employee');
  });

  it('lets the Manager see every status', async () => {
    resetNavigation('/manager/requests');
    render(<StaffRequestList basePath="/manager/requests" defaultStatus="PENDING_APPROVAL" />);
    await screen.findByRole('link', { name: /Monitors/ });

    await userEvent.selectOptions(screen.getByLabelText('Status'), 'All');
    expect(router.push).toHaveBeenCalledWith('/manager/requests?status=ALL');
  });

  it('reads "every status" from the URL without sending it to the API', async () => {
    resetNavigation('/manager/requests', 'status=ALL');
    render(<StaffRequestList basePath="/manager/requests" defaultStatus="PENDING_APPROVAL" />);

    await screen.findByRole('link', { name: /Monitors/ });
    expect(api.listStaffRequests).toHaveBeenCalledWith({ status: undefined, page: 1 });
    expect(screen.getByLabelText('Status')).toHaveValue('');
  });

  it('shows every status by default for Procurement', async () => {
    resetNavigation('/procurement/requests');
    render(<StaffRequestList basePath="/procurement/requests" />);

    expect(await screen.findByRole('link', { name: /Monitors/ })).toHaveAttribute('href', '/procurement/requests/100');
    expect(api.listStaffRequests).toHaveBeenCalledWith({ status: undefined, page: 1 });
  });
});
