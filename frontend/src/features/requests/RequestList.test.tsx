import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { api } from '@/lib/api/endpoints';
import { navigationMock, resetNavigation, router } from '@/test/navigation';
import { RequestList } from './RequestList';

vi.mock('next/navigation', () => navigationMock);
vi.mock('@/lib/api/endpoints', () => ({ api: { listRequests: vi.fn() } }));

const meta = { current_page: 1, last_page: 1, per_page: 25, total: 1 };

describe('RequestList', () => {
  beforeEach(() => resetNavigation('/requests', 'status=SUBMITTED'));

  it('loads the filtered list from the URL and links each row to its detail', async () => {
    vi.mocked(api.listRequests).mockResolvedValue({
      data: [{ id: 3, title: 'Chairs', status: 'SUBMITTED', currency: 'EUR', created_at: '2026-09-28T08:00:00Z', updated_at: '2026-09-28T08:00:00Z' }],
      meta,
    });
    render(<RequestList />);

    expect(screen.getByRole('status')).toHaveTextContent('Loading requests');
    expect(await screen.findByRole('link', { name: /Chairs/ })).toHaveAttribute('href', '/requests/3');
    expect(api.listRequests).toHaveBeenCalledWith({ status: 'SUBMITTED', page: 1 });
  });

  it('changes the filter through the URL', async () => {
    vi.mocked(api.listRequests).mockResolvedValue({ data: [], meta: { ...meta, total: 0 } });
    render(<RequestList />);

    expect(await screen.findByText('No requests with status “Submitted”.')).toBeInTheDocument();
    await userEvent.selectOptions(screen.getByLabelText('Status'), 'DRAFT');

    expect(router.push).toHaveBeenCalledWith('/requests?status=DRAFT');
  });
});
