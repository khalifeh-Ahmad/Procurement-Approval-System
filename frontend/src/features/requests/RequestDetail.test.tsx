import { render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { ApiError } from '@/lib/api/client';
import { api } from '@/lib/api/endpoints';
import { draft } from '@/test/fixtures';
import { navigationMock, resetNavigation } from '@/test/navigation';
import { RequestDetail } from './RequestDetail';

vi.mock('next/navigation', () => navigationMock);
vi.mock('@/lib/api/endpoints', () => ({ api: { getRequest: vi.fn(), submit: vi.fn() } }));

const rejected = draft({
  status: 'REJECTED',
  justification: 'Two developers start in November.',
  currency: 'EUR',
  items: [{ id: 1, description: 'Laptop', quantity: 2 }],
  allowed_actions: [],
  decision: { outcome: 'REJECTED', note: 'Over budget.\n<b>Ask again in Q1</b>', decided_at: '2026-10-02T09:14:03Z' },
  history: [
    { event: 'CREATED', from_status: null, to_status: 'DRAFT', actor_role: 'EMPLOYEE', occurred_at: '2026-09-28T08:00:00Z', note: null },
    { event: 'SUBMITTED', from_status: 'DRAFT', to_status: 'SUBMITTED', actor_role: 'EMPLOYEE', occurred_at: '2026-09-28T08:20:11Z', note: null },
    { event: 'FORWARDED', from_status: 'SUBMITTED', to_status: 'PENDING_APPROVAL', actor_role: 'PROCUREMENT', occurred_at: '2026-09-30T13:05:40Z', note: null },
    // A Manager change, as the Employee receives it: generic, role only, no names or reason.
    { event: 'MANAGER_ASSIGNMENT_CHANGED', from_status: 'PENDING_APPROVAL', to_status: 'PENDING_APPROVAL', actor_role: 'PROCUREMENT', occurred_at: '2026-10-01T08:00:00Z', note: null },
    { event: 'REJECTED', from_status: 'PENDING_APPROVAL', to_status: 'REJECTED', actor_role: 'MANAGER', occurred_at: '2026-10-02T09:14:03Z', note: 'Over budget.\n<b>Ask again in Q1</b>' },
  ],
});

describe('RequestDetail', () => {
  beforeEach(() => resetNavigation('/requests/42'));

  it('shows status, items, and the full decision note as plain text', async () => {
    vi.mocked(api.getRequest).mockResolvedValue(rejected);
    const { container } = render(<RequestDetail id={42} />);

    expect(await screen.findByText('Rejected', { selector: '.badge' })).toBeInTheDocument();
    expect(screen.getByRole('cell', { name: 'Laptop' })).toBeInTheDocument();

    const note = screen.getByTestId('decision-note');
    expect(note.textContent).toBe('Over budget.\n<b>Ask again in Q1</b>');
    expect(container.querySelector('b')).toBeNull(); // never rendered as HTML
    expect(screen.queryByRole('button', { name: /submit/i })).not.toBeInTheDocument();
    expect(screen.queryByRole('link', { name: 'Edit draft' })).not.toBeInTheDocument();
  });

  it('lists the Employee-visible history in order, with roles and notes', async () => {
    vi.mocked(api.getRequest).mockResolvedValue(rejected);
    render(<RequestDetail id={42} />);

    const history = within(await screen.findByRole('region', { name: 'History' }));
    const entries = history.getAllByRole('listitem');
    expect(entries.map((li) => li.querySelector('.history-event')?.textContent)).toEqual([
      'Draft created',
      'Submitted',
      'Forwarded for approval',
      'Approver changed',
      'Rejected',
    ]);
    expect(entries[2]).toHaveTextContent('by Procurement');
    expect(entries[3]).toHaveTextContent('by Procurement');
    expect(entries[4]).toHaveTextContent('by Manager');
    expect(entries[4]).toHaveTextContent('Ask again in Q1');
  });

  it('shows a first approval with its comment, while the request stays pending without a decision', async () => {
    vi.mocked(api.getRequest).mockResolvedValue({
      ...rejected,
      status: 'PENDING_APPROVAL',
      decision: null,
      history: [
        ...rejected.history.slice(0, 3),
        { event: 'LEVEL_1_APPROVED', from_status: 'PENDING_APPROVAL', to_status: 'PENDING_APPROVAL', actor_role: 'MANAGER', occurred_at: '2026-10-01T09:00:00Z', note: 'Needed <b>this quarter</b>' },
      ],
    });
    render(<RequestDetail id={42} />);

    const entry = within(await screen.findByRole('region', { name: 'History' })).getAllByRole('listitem')[3];
    expect(entry.querySelector('.history-event')).toHaveTextContent(/^First approval$/);
    expect(entry).toHaveTextContent('by Manager');
    expect(entry).toHaveTextContent('Needed <b>this quarter</b>'); // plain text
    expect(screen.getByText('Pending approval', { selector: '.badge' })).toBeInTheDocument();
    expect(screen.queryByTestId('decision-note')).not.toBeInTheDocument();
    expect(document.body).not.toHaveTextContent(/level|threshold|10000/i);
  });

  it('offers edit and submit only when the backend lists them, and shows the result', async () => {
    vi.mocked(api.getRequest).mockResolvedValue(draft({ title: 'Ready', justification: 'x', currency: 'EUR' }));
    vi.mocked(api.submit).mockResolvedValue(
      draft({ title: 'Ready', status: 'SUBMITTED', allowed_actions: [] }),
    );
    render(<RequestDetail id={42} />);

    expect(await screen.findByRole('link', { name: 'Edit draft' })).toHaveAttribute('href', '/requests/42/edit');
    await userEvent.click(screen.getByRole('button', { name: 'Submit request' }));

    expect(await screen.findByText('Submitted', { selector: '.badge' })).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Submit request' })).not.toBeInTheDocument();
  });

  it('lists submit problems with a link to fix them', async () => {
    vi.mocked(api.getRequest).mockResolvedValue(draft());
    vi.mocked(api.submit).mockRejectedValue(
      new ApiError(422, 'SUBMISSION_INCOMPLETE', 'The request is incomplete and cannot be submitted.', {
        justification: ['A justification is required.'],
      }),
    );
    render(<RequestDetail id={42} />);

    await userEvent.click(await screen.findByRole('button', { name: 'Submit request' }));

    const alert = await screen.findByRole('alert');
    expect(alert).toHaveTextContent('A justification is required.');
    expect(within(alert).getByRole('link', { name: 'Edit the draft to fix these' })).toBeInTheDocument();
  });

  it('says "not found" for a 404 (missing or someone else’s request)', async () => {
    vi.mocked(api.getRequest).mockRejectedValue(new ApiError(404, 'NOT_FOUND', 'Not found.'));
    render(<RequestDetail id={42} />);

    expect(await screen.findByRole('alert')).toHaveTextContent('This request does not exist, or it is not yours.');
  });

  it('shows a 403 with the server message', async () => {
    vi.mocked(api.getRequest).mockResolvedValue(draft());
    vi.mocked(api.submit).mockRejectedValue(new ApiError(403, 'FORBIDDEN_ROLE', 'Your role cannot perform this action.'));
    render(<RequestDetail id={42} />);

    await userEvent.click(await screen.findByRole('button', { name: 'Submit request' }));

    const alert = await screen.findByRole('alert');
    expect(alert).toHaveTextContent('Not allowed');
    expect(alert).toHaveTextContent('Your role cannot perform this action.');
  });
});
