import { render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { ApiError } from '@/lib/api/client';
import { api } from '@/lib/api/endpoints';
import type { Order, StaffRequestDetail } from '@/lib/api/types';
import { decided, pendingRequest, requestBudget, secondManager, staffRequest, twoLevelRequest } from '@/test/fixtures';
import { navigationMock, resetNavigation } from '@/test/navigation';
import { ManagerRequestDetail } from './ManagerRequestDetail';

vi.mock('next/navigation', () => navigationMock);
vi.mock('@/lib/api/endpoints', () => ({
  api: { getStaffRequest: vi.fn(), approve: vi.fn(), reject: vi.fn() },
}));

const VISIBLE = /Visible to the requester\. Do not include supplier names, amounts, budget figures or the recommendation\./;
const otherManager = { id: 4, name: 'Other Manager', email: 'other@procurement.test', role: 'MANAGER' as const };

const approveForm = () => screen.getByRole('form', { name: 'Approve' });
const rejectForm = () => screen.getByRole('form', { name: 'Reject' });

async function renderPending(request = pendingRequest()) {
  vi.mocked(api.getStaffRequest).mockResolvedValue(request);
  render(<ManagerRequestDetail id={42} />);
  await screen.findByRole('heading', { name: 'Laptops for new hires' });
}

/** Approved, with its order in this status. The API also names the request about it while there is one; the panel does not read that. */
const ordered = (status: Order['status']): StaffRequestDetail => ({
  ...decided(pendingRequest(), 'APPROVED', null),
  order: {
    id: 5,
    status,
    placed_on: '2026-10-05',
    supplier_name: 'Supplier B',
    total_amount: '2950.00',
    currency: 'EUR',
    items: [],
    unsettled_request: null,
  },
});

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

  it.each([
    [{ id: 1, name: 'Operations' }, 'DepartmentOperations'],
    [null, 'DepartmentNot recorded'],
  ])('shows the department %o in the details', async (department, text) => {
    await renderPending(pendingRequest({ department }));

    expect(screen.getByRole('region', { name: 'Details' })).toHaveTextContent(text);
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

    expect(api.approve).toHaveBeenCalledWith(42, { comment: null, expected_approval_level: 1 });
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

    expect(api.approve).toHaveBeenCalledWith(42, { comment: 'OK for Q4', expected_approval_level: 1 });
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

    expect(api.reject).toHaveBeenCalledWith(42, { reason: 'Over budget this quarter', expected_approval_level: 1 });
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
    expect(api.reject).toHaveBeenCalledWith(42, { reason: '   ', expected_approval_level: 1 });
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

  it('assigned back to this Manager before the reload: offers empty forms again and sends nothing itself', async () => {
    const request = pendingRequest();
    await renderPending(request);
    vi.mocked(api.approve).mockRejectedValue(
      new ApiError(403, 'NOT_ASSIGNED_MANAGER', 'Only the Manager assigned to this request can decide it.'),
    );
    vi.mocked(api.getStaffRequest).mockResolvedValue({ ...request });

    await userEvent.type(within(rejectForm()).getByLabelText('Reason for rejecting'), 'Not sure');
    await userEvent.type(within(approveForm()).getByLabelText('Comment (optional)'), 'Fine by me');
    await userEvent.click(within(approveForm()).getByRole('button', { name: 'Approve' }));

    const notice = await screen.findByRole('alert');
    await waitFor(() => expect(notice).toHaveTextContent('The request still awaits your decision.'));
    expect(notice).toHaveTextContent('Fine by me');
    expect(within(approveForm()).getByLabelText('Comment (optional)')).toHaveValue('');
    expect(within(rejectForm()).getByLabelText('Reason for rejecting')).toHaveValue('');
    expect(api.approve).toHaveBeenCalledTimes(1);
  });

  describe('two approvals', () => {
    const recommendation = () => screen.getByRole('region', { name: 'Procurement recommendation' });
    const atLevel2 = (overrides: Partial<StaffRequestDetail> = {}) => twoLevelRequest(2, { allowed_actions: [], ...overrides });

    it('level 1 of 2: says what approving and rejecting do, then confirms the first approval', async () => {
      await renderPending(twoLevelRequest(1));
      expect(recommendation()).toHaveTextContent('Two, for 10000.00 EUR or more (demo policy)');
      expect(recommendation()).toHaveTextContent(/Level 1\s*Waiting for Dev Manager\s*Level 2\s*Next: Dev Manager Two/);
      const forms = screen.getByRole('region', { name: 'Your decision' });
      expect(forms).toHaveTextContent(
        'This is approval 1 of 2. Approving passes the request to Dev Manager Two for the final approval; rejecting is final.',
      );
      expect(within(approveForm()).getByLabelText('Comment (optional)')).toHaveAccessibleDescription(VISIBLE);
      expect(within(rejectForm()).getByLabelText('Reason for rejecting')).toHaveAccessibleDescription(VISIBLE);
      vi.mocked(api.approve).mockResolvedValue(atLevel2());

      await userEvent.type(within(approveForm()).getByLabelText('Comment (optional)'), 'Needed this quarter');
      await userEvent.click(within(approveForm()).getByRole('button', { name: 'Approve (first of two)' }));

      expect(api.approve).toHaveBeenCalledWith(42, { comment: 'Needed this quarter', expected_approval_level: 1 });
      const confirmation = await screen.findByRole('status');
      expect(confirmation).toHaveTextContent('Your approval was recorded');
      expect(confirmation).toHaveTextContent('The request now awaits Dev Manager Two, who gives the final approval.');
      expect(confirmation).toHaveFocus();
      expect(screen.queryByRole('form', { name: /Approve|Reject/ })).not.toBeInTheDocument();
      expect(screen.getByText('Pending approval', { selector: '.badge' })).toBeInTheDocument();
      expect(recommendation()).toHaveTextContent(/Level 1\s*Approved by Dev Manager\s*Level 2\s*Waiting for Dev Manager Two/);
      const history = screen.getByRole('region', { name: 'History' });
      expect(history).toHaveTextContent(/First approval\s*by Dev Manager \(Manager\) · level 1/);
      expect(history).toHaveTextContent('Needed this quarter');
    });

    it('level 1 of 2: a rejection is final', async () => {
      const request = twoLevelRequest(1);
      await renderPending(request);
      vi.mocked(api.reject).mockResolvedValue(decided(request, 'REJECTED', 'Over budget'));

      await userEvent.type(within(rejectForm()).getByLabelText('Reason for rejecting'), 'Over budget');
      await userEvent.click(within(rejectForm()).getByRole('button', { name: 'Reject' }));

      expect(api.reject).toHaveBeenCalledWith(42, { reason: 'Over budget', expected_approval_level: 1 });
      expect(await screen.findByRole('region', { name: 'Rejected' })).toHaveTextContent('Decided by Dev Manager');
      expect(recommendation()).toHaveTextContent(/Level 1\s*Rejected by Dev Manager\s*Level 2\s*Not reached/);
    });

    it.each([
      ['approve', 'APPROVED', 'Approved'],
      ['reject', 'REJECTED', 'Rejected'],
    ] as const)('level 2 of 2: %s sends level 2 and is final', async (action, outcome, label) => {
      const request = twoLevelRequest(2);
      await renderPending(request);
      expect(screen.getByRole('region', { name: 'Your decision' })).toHaveTextContent('This is approval 2 of 2, the final approval.');
      vi.mocked(api[action]).mockResolvedValue(decided(request, outcome, 'Noted', secondManager));

      if (action === 'approve') {
        await userEvent.type(within(approveForm()).getByLabelText('Comment (optional)'), 'Noted');
        await userEvent.click(within(approveForm()).getByRole('button', { name: 'Approve (final approval)' }));
        expect(api.approve).toHaveBeenCalledWith(42, { comment: 'Noted', expected_approval_level: 2 });
      } else {
        await userEvent.type(within(rejectForm()).getByLabelText('Reason for rejecting'), 'Noted');
        await userEvent.click(within(rejectForm()).getByRole('button', { name: 'Reject' }));
        expect(api.reject).toHaveBeenCalledWith(42, { reason: 'Noted', expected_approval_level: 2 });
      }

      expect(await screen.findByRole('region', { name: label })).toHaveTextContent('Decided by Dev Manager Two');
      expect(screen.queryByText('Your approval was recorded')).not.toBeInTheDocument();
      expect(recommendation()).toHaveTextContent(new RegExp(`Level 1\\s*Approved by Dev Manager\\s*Level 2\\s*${label} by Dev Manager Two`));
    });

    it('names the Manager of the current level to a Manager who cannot decide now', async () => {
      await renderPending(twoLevelRequest(1, { allowed_actions: [] }));
      expect(
        screen.getByText('Approval 1 of 2 is assigned to Dev Manager. Only they can approve or reject this request now.'),
      ).toBeInTheDocument();
    });

    it('names the level-2 Manager once level 1 has approved', async () => {
      await renderPending(atLevel2());
      expect(
        screen.getByText('Approval 2 of 2 is assigned to Dev Manager Two. Only they can approve or reject this request now.'),
      ).toBeInTheDocument();
    });

    it('stale level: waits for the latest request, says what happened, keeps the text, never resends', async () => {
      await renderPending(twoLevelRequest(1));
      vi.mocked(api.approve).mockRejectedValue(
        new ApiError(409, 'APPROVAL_LEVEL_CHANGED', 'This request has moved to another approval level; review it before continuing.', {}, {
          current_status: 'PENDING_APPROVAL',
          current_approval_level: 2,
        }),
      );
      let load!: (request: StaffRequestDetail) => void;
      vi.mocked(api.getStaffRequest).mockReturnValue(new Promise((resolve) => (load = resolve)));

      await userEvent.type(within(approveForm()).getByLabelText('Comment (optional)'), 'Fine by me');
      await userEvent.click(within(approveForm()).getByRole('button', { name: 'Approve (first of two)' }));

      // The status on screen already matches the refusal; the level does not yet.
      const notice = await screen.findByRole('alert');
      expect(notice).toHaveTextContent('Loading the latest version of the request…');
      expect(notice).not.toHaveTextContent('Level 1 was already approved');

      load(atLevel2());
      await waitFor(() =>
        expect(notice).toHaveTextContent('Level 1 was already approved by Dev Manager. The request now awaits Dev Manager Two.'),
      );
      expect(notice).toHaveTextContent('Your comment was not saved:');
      expect(notice).toHaveTextContent('Fine by me');
      expect(screen.queryByText('Your approval was recorded')).not.toBeInTheDocument();
      expect(screen.queryByRole('form', { name: /Approve|Reject/ })).not.toBeInTheDocument();
      expect(api.getStaffRequest).toHaveBeenCalledTimes(2);
      expect(api.approve).toHaveBeenCalledTimes(1);
      expect(api.reject).not.toHaveBeenCalled();
    });

    it('level 2 reassigned while open: names the new level-2 Manager, not the level-1 one', async () => {
      const request = twoLevelRequest(2);
      await renderPending(request);
      vi.mocked(api.reject).mockRejectedValue(
        new ApiError(403, 'NOT_ASSIGNED_MANAGER', 'Only the Manager assigned to this request can decide it.'),
      );
      vi.mocked(api.getStaffRequest).mockResolvedValue(
        atLevel2({ approval: { ...request.approval!, second_manager: { id: 5, name: 'Third Manager' } } }),
      );

      await userEvent.type(within(rejectForm()).getByLabelText('Reason for rejecting'), 'Too expensive');
      await userEvent.click(within(rejectForm()).getByRole('button', { name: 'Reject' }));

      const notice = await screen.findByRole('alert');
      await waitFor(() =>
        expect(notice).toHaveTextContent('This request is now assigned to Third Manager. Only they can approve or reject it.'),
      );
      expect(notice).toHaveTextContent('Too expensive');
      expect(recommendation()).toHaveTextContent('Waiting for Third Manager (forwarded to Dev Manager Two)');
      expect(api.reject).toHaveBeenCalledTimes(1);
    });
  });

  describe('budget', () => {
    const panel = () => screen.getByRole('region', { name: 'Budget' });
    const reserved = (amount: string) => `EUR ${amount} is reserved for this request and already taken off the available amount.`;
    const FINAL = 'Approving keeps it as an approved commitment. Rejecting releases it.';

    it.each([
      ['one level', pendingRequest(), `${reserved('2,950.00')} ${FINAL}`],
      [
        'level 1 of 2',
        twoLevelRequest(1),
        `${reserved('12,000.00')} Approving keeps the reservation and passes the request on. Rejecting releases it.`,
      ],
      ['level 2 of 2', twoLevelRequest(2), `${reserved('12,000.00')} ${FINAL}`],
      ['a Manager who may not decide', pendingRequest({ allowed_actions: [] }), reserved('2,950.00')],
      [
        'approved',
        decided(pendingRequest(), 'APPROVED', null),
        'EUR 2,950.00 is approved for this request and already taken off the available amount.',
      ],
      ...(['ISSUED', 'CANCELLATION_REQUESTED', 'CANCELLATION_DECLINED', 'CORRECTION_REQUESTED', 'CORRECTION_DECLINED', 'CLOSED'] as const).map(
        (status): [string, StaffRequestDetail, string] => [
          `an order that is ${status}`,
          ordered(status),
          'EUR 2,950.00 is approved for this request and already taken off the available amount.',
        ],
      ),
      [
        'a cancelled order',
        ordered('CANCELLED'),
        'EUR 2,950.00 was released when the cancellation of its order was confirmed. The figures no longer include it.',
      ],
      [
        'rejected',
        decided(pendingRequest(), 'REJECTED', 'No'),
        'EUR 2,950.00 was released when this request was rejected. The figures no longer include it.',
      ],
    ])('says what this request has to do with the figures: %s', async (_, request, sentence) => {
      await renderPending(request);

      expect(within(panel()).getByText(sentence)).toBeInTheDocument(); // the whole paragraph
      expect(document.body).not.toHaveTextContent(/spent/i);
    });

    it('shows the figures as the API sends them, before the decision', async () => {
      await renderPending(
        pendingRequest({
          budget: requestBudget({ reserved_amount: '7500.00', approved_amount: '30000.00', available_amount: '22500.00' }),
        }),
      );

      expect(within(panel()).getByText('Operations · 2027 · EUR')).toBeInTheDocument();
      expect(within(panel()).getByText('EUR 22,500.00').parentElement).toHaveTextContent('EUR 22,500.00 available');
      expect(within(panel()).getByText('Allocated').nextElementSibling).toHaveTextContent('EUR 60,000.00');
      expect(within(panel()).getByText('Reserved').nextElementSibling).toHaveTextContent('EUR 7,500.00');
      expect(within(panel()).getByText('Approved').nextElementSibling).toHaveTextContent('EUR 30,000.00');
      expect(panel().nextElementSibling).toBe(screen.getByRole('region', { name: 'Your decision' }));
    });

    it('says that an older request is not part of any budget', async () => {
      await renderPending(pendingRequest({ budget: null }));

      expect(panel()).toHaveTextContent(
        /^BudgetThis request was forwarded before budgets were used, so it is not part of any budget\.$/,
      );
    });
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
