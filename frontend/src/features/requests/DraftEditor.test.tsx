import { render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { ApiError } from '@/lib/api/client';
import { api } from '@/lib/api/endpoints';
import { draft } from '@/test/fixtures';
import { navigationMock, resetNavigation, router } from '@/test/navigation';
import { EditDraft, NewDraft } from './DraftEditor';

vi.mock('next/navigation', () => navigationMock);
vi.mock('@/lib/api/endpoints', () => ({
  api: { getRequest: vi.fn(), currencies: vi.fn(), createDraft: vi.fn(), replaceDraft: vi.fn(), submit: vi.fn() },
}));

const item = (n: number) => screen.getByRole('group', { name: `Item ${n}` });

describe('Draft editor', () => {
  beforeEach(() => {
    resetNavigation('/requests/42/edit');
    vi.mocked(api.currencies).mockResolvedValue(['EUR', 'USD', 'GBP']);
  });

  it('creates a draft with blanks sent as null, then opens its edit screen', async () => {
    vi.mocked(api.createDraft).mockResolvedValue(draft({ id: 9 }));
    render(<NewDraft />);

    await userEvent.type(screen.getByLabelText('Title'), 'Monitors');
    await userEvent.type(within(item(1)).getByLabelText('Item 1 description'), 'Monitor');
    await userEvent.type(within(item(1)).getByLabelText('Quantity'), '3');
    await userEvent.click(screen.getByRole('button', { name: 'Save draft' }));

    expect(api.createDraft).toHaveBeenCalledWith({
      title: 'Monitors',
      justification: null,
      currency: null,
      items: [{ description: 'Monitor', quantity: 3 }],
    });
    await waitFor(() => expect(router.replace).toHaveBeenCalledWith('/requests/9/edit?saved=1'));
  });

  it('refuses a quantity that is not a whole number without calling the API', async () => {
    vi.mocked(api.getRequest).mockResolvedValue(draft());
    render(<EditDraft id={42} />);

    await userEvent.type(within(await screen.findByRole('group', { name: 'Item 1' })).getByLabelText('Quantity'), '2.5');
    await userEvent.click(screen.getByRole('button', { name: 'Save draft' }));

    expect(await screen.findByText('Item 1: enter the quantity as a whole number.')).toBeInTheDocument();
    expect(within(item(1)).getByLabelText('Quantity')).toHaveAttribute('aria-invalid', 'true');
    expect(api.replaceDraft).not.toHaveBeenCalled();
  });

  it('saves before submitting, and shows every submit problem next to its field', async () => {
    vi.mocked(api.getRequest).mockResolvedValue(draft());
    vi.mocked(api.replaceDraft).mockImplementation(async (_id, input) =>
      draft({ items: input.items.map((it, i) => ({ id: i + 1, ...it })) }),
    );
    vi.mocked(api.submit).mockRejectedValue(
      new ApiError(422, 'SUBMISSION_INCOMPLETE', 'The request is incomplete and cannot be submitted.', {
        justification: ['A justification is required.'],
        currency: ['A currency is required.'],
        'items.0.quantity': ['Item 1 needs a quantity of at least 1.'],
      }),
    );
    render(<EditDraft id={42} />);

    await userEvent.click(await screen.findByRole('button', { name: 'Save and submit' }));

    const alert = await screen.findByRole('alert');
    expect(alert).toHaveTextContent('The request is incomplete and cannot be submitted.');
    expect(within(alert).getAllByRole('listitem')).toHaveLength(3);

    expect(screen.getByLabelText('Justification')).toHaveAccessibleDescription('A justification is required.');
    expect(screen.getByLabelText('Currency')).toHaveAccessibleDescription('A currency is required.');
    expect(within(item(1)).getByLabelText('Quantity')).toHaveAccessibleDescription(
      'Item 1 needs a quantity of at least 1.',
    );

    expect(vi.mocked(api.replaceDraft).mock.invocationCallOrder[0]).toBeLessThan(
      vi.mocked(api.submit).mock.invocationCallOrder[0],
    );
    expect(screen.getByRole('status')).toHaveTextContent(
      'Your changes were saved as a draft, but the request was not submitted.',
    );
    expect(router.push).not.toHaveBeenCalled();
  });

  it('does not submit, or claim a save, when saving fails during Save and submit', async () => {
    vi.mocked(api.getRequest).mockResolvedValue(draft());
    vi.mocked(api.replaceDraft).mockRejectedValue(
      new ApiError(422, 'VALIDATION_FAILED', 'The given data was invalid.', { title: ['The title is too long.'] }),
    );
    render(<EditDraft id={42} />);

    await userEvent.click(await screen.findByRole('button', { name: 'Save and submit' }));

    expect(await screen.findByRole('alert')).toHaveTextContent('The title is too long.');
    expect(screen.queryByRole('status')).not.toBeInTheDocument();
    expect(api.submit).not.toHaveBeenCalled();
  });

  it('goes to the request after a successful submit', async () => {
    vi.mocked(api.getRequest).mockResolvedValue(draft());
    vi.mocked(api.replaceDraft).mockResolvedValue(draft());
    vi.mocked(api.submit).mockResolvedValue(draft({ status: 'SUBMITTED', allowed_actions: [] }));
    render(<EditDraft id={42} />);

    await userEvent.click(await screen.findByRole('button', { name: 'Save and submit' }));

    await waitFor(() => expect(router.push).toHaveBeenCalledWith('/requests/42'));
  });

  it('on 409 explains the request is no longer a draft and reloads it on request', async () => {
    vi.mocked(api.getRequest)
      .mockResolvedValueOnce(draft())
      .mockResolvedValueOnce(draft({ status: 'SUBMITTED', allowed_actions: [], updated_at: '2026-09-29T00:00:00Z' }));
    vi.mocked(api.replaceDraft).mockRejectedValue(
      new ApiError(409, 'REQUEST_NOT_DRAFT', 'Request has already been submitted.', {}, { current_status: 'SUBMITTED' }),
    );
    render(<EditDraft id={42} />);

    await userEvent.click(await screen.findByRole('button', { name: 'Save draft' }));
    const alert = await screen.findByRole('alert');
    expect(alert).toHaveTextContent('This request has changed');
    expect(alert).toHaveTextContent('Request has already been submitted.');

    await userEvent.click(within(alert).getByRole('button', { name: 'Reload request' }));

    expect(await screen.findByText('This request can no longer be edited')).toBeInTheDocument();
    expect(api.getRequest).toHaveBeenCalledTimes(2);
  });

  it('does not offer editing when the backend does not allow it', async () => {
    vi.mocked(api.getRequest).mockResolvedValue(draft({ status: 'APPROVED', allowed_actions: [] }));
    render(<EditDraft id={42} />);

    expect(await screen.findByText('This request can no longer be edited')).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Save draft' })).not.toBeInTheDocument();
  });

  it('adds and removes item rows', async () => {
    vi.mocked(api.getRequest).mockResolvedValue(draft());
    vi.mocked(api.replaceDraft).mockResolvedValue(draft({ items: [] }));
    render(<EditDraft id={42} />);

    await userEvent.click(await screen.findByRole('button', { name: 'Add item' }));
    expect(screen.getAllByRole('group', { name: /^Item \d$/ })).toHaveLength(2);

    await userEvent.click(screen.getByRole('button', { name: 'Remove item 1' }));
    await userEvent.click(screen.getByRole('button', { name: 'Remove item 1' }));
    expect(screen.getByText('No items yet.')).toBeInTheDocument();

    await userEvent.click(screen.getByRole('button', { name: 'Save draft' }));
    expect(api.replaceDraft).toHaveBeenCalledWith(42, { title: 'Laptops', justification: null, currency: null, items: [] });
    expect(await screen.findByText('Draft saved.')).toBeInTheDocument();
  });
});
