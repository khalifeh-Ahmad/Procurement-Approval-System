import { render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { ApiError } from '@/lib/api/client';
import { api } from '@/lib/api/endpoints';
import { decided, pendingRequest, staffRequest } from '@/test/fixtures';
import { navigationMock, resetNavigation } from '@/test/navigation';
import { ManagerRequestDetail } from './ManagerRequestDetail';

vi.mock('next/navigation', () => navigationMock);
vi.mock('@/lib/api/endpoints', () => ({
  api: { getStaffRequest: vi.fn(), approve: vi.fn(), reject: vi.fn() },
}));

const VISIBLE = /Visible to the requester\. Do not include supplier names, amounts or the recommendation\./;
const otherManager = { id: 4, name: 'Other Manager', email: 'other@procurement.test', role: 'MANAGER' as const };

const approveForm = () => screen.getByRole('form', { name: 'Approve' });
const rejectForm = () => screen.getByRole('form', { name: 'Reject' });

async function renderPending(request = pendingRequest()) {
  vi.mocked(api.getStaffRequest).mockResolvedValue(request);
  render(<ManagerRequestDetail id={42} />);
  await screen.findByRole('heading', { name: 'Laptops for new hires' });
}

describe('ManagerRequestDetail', () => {
  beforeEach(() => {
    resetNavigation('/manager/requests/42');
    vi.mocked(api.approve).mockReset();
    vi.mocked(api.reject).mockReset();
    vi.mocked(api.getStaffRequest).mockReset();
  });

  it('shows the request, quotations, the selected quotation, the recommendation and the history', async () => {
    await renderPending();

    expect(screen.getByText('Pending approval', { selector: '.badge' })).toBeInTheDocument();
    expect(screen.getByRole('region', { name: 'Details' })).toHaveTextContent('Dev Employee');
    expect(screen.getByRole('region', { name: 'Items' })).toHaveTextContent('Laptop');

    const recommendation = screen.getByRole('region', { name: 'Procurement recommendation' });
    expect(recommendation).toHaveTextContent('Supplier B — 2950.00 EUR');
    expect(recommendation).toHaveTextContent('Lowest price, 5-day delivery');
    expect(recommendation).toHaveTextContent('Dev Procurement');

    const quotations = screen.getByRole('region', { name: 'Quotations' });
    expect(within(quotations).getByRole('row', { name: /Supplier B.*Selected/ })).toBeInTheDocument();
    expect(within(quotations).getByRole('cell', { name: '3100.00 EUR' })).toBeInTheDocument();
    // Read-only for the Manager: allowed_actions has no quotation actions.
    expect(within(quotations).queryByRole('button')).not.toBeInTheDocument();

    expect(screen.getByRole('region', { name: 'History' })).toHaveTextContent(/Forwarded for approval\s*by Dev Procurement/);
  });

  it('says beside both note fields, before submission, that the Employee will see the text', async () => {
    await renderPending();

    expect(within(approveForm()).getByLabelText('Comment (optional)')).toHaveAccessibleDescription(VISIBLE);
    expect(within(rejectForm()).getByLabelText('Reason for rejecting')).toHaveAccessibleDescription(VISIBLE);
    expect(screen.queryByText(/private|internal/i)).not.toBeInTheDocument();
  });

  it('approves without a comment (sent as null) and then shows the final state read-only', async () => {
    const request = pendingRequest();
    await renderPending(request);
    vi.mocked(api.approve).mockResolvedValue(decided(request, 'APPROVED', null));

    await userEvent.click(within(approveForm()).getByRole('button', { name: 'Approve' }));

    expect(api.approve).toHaveBeenCalledWith(42, { comment: null });
    const decision = await screen.findByRole('region', { name: 'Approved' });
    expect(decision).toHaveTextContent('Decided by Dev Manager');
    expect(decision).toHaveTextContent('No comment was given.');
    expect(screen.getByText('Approved', { selector: '.badge' })).toBeInTheDocument();
    expect(screen.queryByRole('form', { name: 'Approve' })).not.toBeInTheDocument();
    expect(screen.queryByRole('form', { name: 'Reject' })).not.toBeInTheDocument();
    expect(api.reject).not.toHaveBeenCalled();
  });

  it('approves with a comment, which is then shown as the requester will see it', async () => {
    const request = pendingRequest();
    await renderPending(request);
    vi.mocked(api.approve).mockResolvedValue(decided(request, 'APPROVED', 'OK for Q4'));

    await userEvent.type(within(approveForm()).getByLabelText('Comment (optional)'), 'OK for Q4');
    await userEvent.click(within(approveForm()).getByRole('button', { name: 'Approve' }));

    expect(api.approve).toHaveBeenCalledWith(42, { comment: 'OK for Q4' });
    const decision = await screen.findByRole('region', { name: 'Approved' });
    expect(within(decision).getByTestId('decision-note')).toHaveTextContent('OK for Q4');
    expect(decision).toHaveTextContent('The requester sees this text.');
  });

  it('rejects with a reason and shows the rejection read-only', async () => {
    const request = pendingRequest();
    await renderPending(request);
    vi.mocked(api.reject).mockResolvedValue(decided(request, 'REJECTED', 'Over budget this quarter'));

    await userEvent.type(within(rejectForm()).getByLabelText('Reason for rejecting'), 'Over budget this quarter');
    await userEvent.click(within(rejectForm()).getByRole('button', { name: 'Reject' }));

    expect(api.reject).toHaveBeenCalledWith(42, { reason: 'Over budget this quarter' });
    const decision = await screen.findByRole('region', { name: 'Rejected' });
    expect(within(decision).getByTestId('decision-note')).toHaveTextContent('Over budget this quarter');
    expect(screen.getByText('Rejected', { selector: '.badge' })).toBeInTheDocument();
    expect(screen.queryByRole('form', { name: 'Reject' })).not.toBeInTheDocument();
    expect(api.approve).not.toHaveBeenCalled();
  });

  it('shows the API’s 422 for a blank reason next to the field, and nothing changes', async () => {
    await renderPending();
    vi.mocked(api.reject).mockRejectedValue(
      new ApiError(422, 'VALIDATION_FAILED', 'The given data was invalid.', { reason: ['The reason field is required.'] }),
    );

    await userEvent.type(within(rejectForm()).getByLabelText('Reason for rejecting'), '   ');
    await userEvent.click(within(rejectForm()).getByRole('button', { name: 'Reject' }));

    // Sent as typed: the API decides that whitespace is blank.
    expect(api.reject).toHaveBeenCalledWith(42, { reason: '   ' });
    const field = within(rejectForm()).getByLabelText('Reason for rejecting');
    await waitFor(() => expect(field).toHaveAttribute('aria-invalid', 'true'));
    expect(field).toHaveAccessibleDescription(/The reason field is required\./);
    expect(field).toHaveAccessibleDescription(VISIBLE);
    expect(screen.getByText('Pending approval', { selector: '.badge' })).toBeInTheDocument();
    expect(within(rejectForm()).getByRole('button', { name: 'Reject' })).toBeEnabled();
    expect(api.getStaffRequest).toHaveBeenCalledTimes(1); // a 422 is not a reason to reload
  });

  it('sends one decision at a time: both buttons are disabled while one is being sent', async () => {
    const request = pendingRequest();
    await renderPending(request);
    let finish!: (value: ReturnType<typeof decided>) => void;
    vi.mocked(api.approve).mockReturnValue(new Promise((resolve) => (finish = resolve)));

    await userEvent.click(within(approveForm()).getByRole('button', { name: 'Approve' }));

    expect(within(approveForm()).getByRole('button', { name: 'Approving…' })).toBeDisabled();
    expect(within(rejectForm()).getByRole('button', { name: 'Reject' })).toBeDisabled();
    finish(decided(request, 'APPROVED', null));
    expect(await screen.findByRole('region', { name: 'Approved' })).toBeInTheDocument();
  });

  it('offers no decision when allowed_actions does not list approve/reject', async () => {
    await renderPending(staffRequest({ allowed_actions: [] }));

    expect(screen.queryByRole('form', { name: 'Approve' })).not.toBeInTheDocument();
    expect(screen.queryByRole('form', { name: 'Reject' })).not.toBeInTheDocument();
    expect(screen.queryByRole('region', { name: 'Your decision' })).not.toBeInTheDocument();
  });

  it('shows only the action the API allows', async () => {
    await renderPending(pendingRequest({ allowed_actions: ['reject'] }));

    expect(screen.queryByRole('form', { name: 'Approve' })).not.toBeInTheDocument();
    expect(rejectForm()).toBeInTheDocument();
  });

  it('stale screen: another Manager rejected first — shows their decision, never retries or rejects', async () => {
    const request = pendingRequest();
    await renderPending(request);
    vi.mocked(api.approve).mockRejectedValue(
      new ApiError(409, 'ALREADY_DECIDED', 'This request has already been decided by another user. Reload to see the outcome.', {}, { current_status: 'REJECTED' }),
    );
    vi.mocked(api.getStaffRequest).mockResolvedValue(decided(request, 'REJECTED', 'Not this quarter', otherManager));

    await userEvent.type(within(approveForm()).getByLabelText('Comment (optional)'), 'Fine by me');
    await userEvent.click(within(approveForm()).getByRole('button', { name: 'Approve' }));

    const notice = await screen.findByRole('alert');
    expect(notice).toHaveTextContent('Your decision was not recorded');
    await waitFor(() => expect(notice).toHaveTextContent(/already rejected by Other Manager/));
    expect(notice).toHaveTextContent('Your comment was not saved:');
    expect(notice).toHaveTextContent('Fine by me');
    expect(notice).toHaveFocus();

    // The page now shows the actual outcome, from the reloaded request.
    expect(screen.getByText('Rejected', { selector: '.badge' })).toBeInTheDocument();
    const decision = screen.getByRole('region', { name: 'Rejected' });
    expect(decision).toHaveTextContent('Decided by Other Manager');
    expect(within(decision).getByTestId('decision-note')).toHaveTextContent('Not this quarter');
    expect(screen.queryByRole('form', { name: 'Approve' })).not.toBeInTheDocument();

    expect(api.getStaffRequest).toHaveBeenCalledTimes(2);
    expect(api.approve).toHaveBeenCalledTimes(1);
    expect(api.reject).not.toHaveBeenCalled();
  });

  it('stale screen: another Manager approved while this one was rejecting — never approves in its place', async () => {
    const request = pendingRequest();
    await renderPending(request);
    vi.mocked(api.reject).mockRejectedValue(
      new ApiError(409, 'ALREADY_DECIDED', 'This request has already been decided by another user.', {}, { current_status: 'APPROVED' }),
    );
    vi.mocked(api.getStaffRequest).mockResolvedValue(decided(request, 'APPROVED', 'Go ahead', otherManager));

    await userEvent.type(within(rejectForm()).getByLabelText('Reason for rejecting'), 'Too expensive');
    await userEvent.click(within(rejectForm()).getByRole('button', { name: 'Reject' }));

    const notice = await screen.findByRole('alert');
    await waitFor(() => expect(notice).toHaveTextContent(/already approved by Other Manager/));
    expect(notice).toHaveTextContent('Your reason was not saved:');
    expect(screen.getByRole('region', { name: 'Approved' })).toHaveTextContent('Go ahead');
    expect(api.reject).toHaveBeenCalledTimes(1);
    expect(api.approve).not.toHaveBeenCalled();
  });

  it('shows who decides, read-only, to a Manager who is not assigned', async () => {
    await renderPending(pendingRequest({ assigned_manager: { id: 4, name: 'Other Manager' }, allowed_actions: [] }));

    expect(screen.getByText('Assigned to Other Manager. Only they can approve or reject this request.')).toBeInTheDocument();
    expect(screen.getByRole('region', { name: 'Procurement recommendation' })).toHaveTextContent(/Manager who decides\s*Other Manager/);
    expect(screen.queryByRole('form', { name: /Approve|Reject/ })).not.toBeInTheDocument();
  });

  it('says that a request without a Manager must be assigned by Procurement first', async () => {
    await renderPending(pendingRequest({ assigned_manager: null, allowed_actions: [] }));

    expect(
      screen.getByText('No Manager is assigned yet. Procurement must assign one before this request can be decided.'),
    ).toBeInTheDocument();
    expect(screen.queryByRole('form', { name: /Approve|Reject/ })).not.toBeInTheDocument();
  });

  it('reassigned while open: NOT_ASSIGNED_MANAGER shows the new Manager, keeps the text, never retries', async () => {
    const request = pendingRequest();
    await renderPending(request);
    vi.mocked(api.approve).mockRejectedValue(
      new ApiError(403, 'NOT_ASSIGNED_MANAGER', 'Only the Manager assigned to this request can decide it.'),
    );
    vi.mocked(api.getStaffRequest).mockResolvedValue({
      ...request,
      assigned_manager: { id: 4, name: 'Other Manager' },
      allowed_actions: [],
    });

    await userEvent.type(within(approveForm()).getByLabelText('Comment (optional)'), 'Fine by me');
    await userEvent.click(within(approveForm()).getByRole('button', { name: 'Approve' }));

    const notice = await screen.findByRole('alert');
    expect(notice).toHaveTextContent('Your decision was not recorded');
    await waitFor(() =>
      expect(notice).toHaveTextContent('This request is now assigned to Other Manager. Only they can approve or reject it.'),
    );
    expect(notice).toHaveTextContent('Your comment was not saved:');
    expect(notice).toHaveTextContent('Fine by me');
    expect(screen.getByText('Pending approval', { selector: '.badge' })).toBeInTheDocument();
    expect(screen.queryByRole('form', { name: /Approve|Reject/ })).not.toBeInTheDocument();
    expect(api.getStaffRequest).toHaveBeenCalledTimes(2);
    expect(api.approve).toHaveBeenCalledTimes(1);
    expect(api.reject).not.toHaveBeenCalled();
  });

  it('shows role-neutral wording when the request does not exist', async () => {
    vi.mocked(api.getStaffRequest).mockRejectedValue(new ApiError(404, 'NOT_FOUND', 'Not found.'));
    render(<ManagerRequestDetail id={999} />);

    const alert = await screen.findByRole('alert');
    expect(alert).toHaveTextContent('This request does not exist.');
    expect(alert).not.toHaveTextContent('not yours');
    expect(screen.getByRole('link', { name: 'Back to requests' })).toHaveAttribute('href', '/manager/requests');
  });
});
