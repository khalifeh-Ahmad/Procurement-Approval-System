import { act, fireEvent, render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { ApiError } from '@/lib/api/client';
import { api } from '@/lib/api/endpoints';
import type { Overview } from '@/lib/api/types';
import { actionItem, overview } from '@/test/fixtures';
import { StaffOverview } from './StaffOverview';

// West of UTC, set before the date formatters are created: there, the first moment of a UTC month
// still belongs to the previous month.
vi.hoisted(() => {
  process.env.TZ = 'America/Los_Angeles';
});

vi.mock('@/lib/api/endpoints', () => ({ api: { getOverview: vi.fn() } }));

const NOW = '2026-12-17T12:00:00Z'; // 04:00 in Los Angeles

async function renderOverview(data: Overview, role: 'PROCUREMENT' | 'MANAGER' = 'PROCUREMENT') {
  vi.mocked(api.getOverview).mockResolvedValue(data);
  const view = render(<StaffOverview role={role} />);
  await screen.findByRole('heading', { level: 1 });
  return view;
}

const panel = (name: string) => within(screen.getByRole('region', { name }));
/** The `dd` of a key figure, found by its visible label. */
const figure = (label: string) => screen.getByText(label, { selector: 'dt' }).nextElementSibling;
const plot = () => screen.getByRole('group', { name: /^Requests over time/ });
const tooltip = () => plot().querySelector('[aria-live]')!;
const months = () =>
  within(screen.getByRole('table'))
    .getAllByRole('rowheader')
    .map((cell) => cell.textContent);

describe('StaffOverview', () => {
  beforeEach(() => {
    vi.useFakeTimers({ toFake: ['Date'], now: new Date(NOW) });
  });

  afterEach(() => {
    vi.useRealTimers();
    vi.unstubAllGlobals();
  });

  it('shows only a loading state until the figures arrive', async () => {
    let resolve!: (data: Overview) => void;
    vi.mocked(api.getOverview).mockReturnValue(new Promise((r) => (resolve = r)));

    render(<StaffOverview role="PROCUREMENT" />);
    expect(screen.getByRole('status')).toHaveTextContent('Loading overview…');
    expect(screen.queryByRole('heading')).not.toBeInTheDocument();

    await act(async () => resolve(overview()));
    expect(screen.getByRole('heading', { level: 1, name: 'Procurement Overview' })).toBeInTheDocument();
    expect(screen.queryByRole('status')).not.toBeInTheDocument();
  });

  it('shows the error, and "Try again" loads once more', async () => {
    vi.mocked(api.getOverview)
      .mockRejectedValueOnce(new ApiError(500, 'SERVER_ERROR', 'Server Error'))
      .mockResolvedValueOnce(overview());

    render(<StaffOverview role="PROCUREMENT" />);
    expect(await screen.findByRole('alert')).toHaveTextContent('Server Error');
    expect(screen.queryByRole('heading')).not.toBeInTheDocument();

    await userEvent.click(screen.getByRole('button', { name: 'Try again' }));
    expect(await screen.findByRole('heading', { level: 1 })).toBeInTheDocument();
    expect(screen.queryByRole('alert')).not.toBeInTheDocument();
    expect(api.getOverview).toHaveBeenCalledTimes(2);
  });

  it('says so in every panel when there is nothing yet', async () => {
    await renderOverview(
      overview({
        status_counts: { SUBMITTED: 0, PENDING_APPROVAL: 0, APPROVED: 0, REJECTED: 0 },
        monthly: overview().monthly.map(({ month }) => ({ month, submitted: 0, approved: 0, rejected: 0 })),
        approved_value: [],
        needs_action: { total: 0, items: [] },
      }),
    );

    expect(figure('Waiting for you')).toHaveTextContent(/^0$/);
    expect(panel('Needs your action').getByText('Nothing is waiting for you.')).toBeInTheDocument();
    expect(panel('Needs your action').getAllByRole('link')).toHaveLength(1);
    expect(panel('Needs your action').getByRole('link', { name: 'View all requests' })).toHaveAttribute('href', '/procurement/requests?status=ALL');
    expect(panel('Requests over time').getByText('No requests in this period.')).toBeInTheDocument();
    expect(screen.queryByRole('group', { name: /^Requests over time/ })).not.toBeInTheDocument(); // nothing to step through
    expect(panel('Approved value').getByText('Nothing approved yet.')).toBeInTheDocument();
    expect(panel('Status mix').getByText('No submitted requests yet.')).toBeInTheDocument();
    expect(panel('Status mix').getAllByRole('listitem').map((row) => row.textContent)).toEqual([
      'Submitted 0 0%',
      'Pending approval 0 0%',
      'Approved 0 0%',
      'Rejected 0 0%',
    ]);
  });

  it('shows the key figures and the status mix from the response', async () => {
    await renderOverview(overview({ needs_action: { total: 9, items: [actionItem()] } }));

    expect(figure('Waiting for you')).toHaveTextContent(/^9$/);
    expect(figure('With Managers')).toHaveTextContent(/^8$/);
    expect(figure('Decided this month')).toHaveTextContent(/^3$/); // December: 1 approved + 2 rejected
    expect(panel('Status mix').getByText('49', { selector: 'strong' })).toBeInTheDocument();
    expect(panel('Status mix').getAllByRole('listitem').map((row) => row.textContent)).toEqual([
      'Submitted 4 8%',
      'Pending approval 8 16%',
      'Approved 30 61%',
      'Rejected 7 14%',
    ]);
  });

  describe('per role', () => {
    it('gives Procurement its title, links, and cards about submitted requests', async () => {
      await renderOverview(overview({ needs_action: { total: 2, items: [actionItem({ id: 100 }), actionItem({ id: 101, title: 'Monitors', currency: 'USD' })] } }));

      expect(screen.getByRole('heading', { level: 1, name: 'Procurement Overview' })).toBeInTheDocument();
      const actions = panel('Needs your action');
      expect(actions.getByRole('link', { name: 'View all 2 waiting requests' })).toHaveAttribute('href', '/procurement/requests?status=SUBMITTED');
      expect(panel('Status mix').getByRole('link', { name: 'View all requests' })).toHaveAttribute('href', '/procurement/requests?status=ALL');

      const card = actions.getByRole('link', { name: /Laptops for new hires/ });
      expect(card).toHaveAttribute('href', '/procurement/requests/100');
      expect(card).toHaveTextContent('Submitted Dec 2');
      expect(card).toHaveTextContent('Dev Employee');
      expect(card).toHaveTextContent('15 days');
      expect(card).toHaveTextContent('waiting · EUR');
      expect(actions.getByRole('link', { name: /Monitors/ })).toHaveAttribute('href', '/procurement/requests/101');
    });

    it('gives a Manager theirs, with the recommended amount', async () => {
      const item = actionItem({ status: 'PENDING_APPROVAL', selected_amount: '2950.00', approval_level: 1 });
      await renderOverview(overview({ needs_action: { total: 1, items: [item] } }), 'MANAGER');

      expect(screen.getByRole('heading', { level: 1, name: 'Approvals Overview' })).toBeInTheDocument();
      const actions = panel('Needs your action');
      expect(actions.getByRole('link', { name: 'View 1 waiting request' })).toHaveAttribute('href', '/manager/requests');
      expect(panel('Status mix').getByRole('link', { name: 'View all requests' })).toHaveAttribute('href', '/manager/requests?status=ALL&assigned=ALL');

      const card = actions.getByRole('link', { name: /Laptops for new hires/ });
      expect(card).toHaveAttribute('href', '/manager/requests/100');
      expect(card).toHaveTextContent('Forwarded Dec 2');
      expect(card).toHaveTextContent('Dev Employee');
      expect(card).toHaveTextContent('2,950.00 EUR');
      expect(card).toHaveTextContent('Waiting 15 days');
    });

    it('dates a card at level 2 by the first approval, when it began waiting for this Manager', async () => {
      const item = actionItem({ status: 'PENDING_APPROVAL', selected_amount: '12000.00', approval_level: 2 });
      await renderOverview(overview({ needs_action: { total: 1, items: [item] } }), 'MANAGER');

      const card = panel('Needs your action').getByRole('link', { name: /Laptops for new hires/ });
      expect(card).toHaveTextContent('First approved Dec 2');
      expect(card).not.toHaveTextContent('Forwarded');
      expect(card).toHaveTextContent('Waiting 15 days');
    });
  });

  it('adds a text link under the cards only when more are waiting than are shown', async () => {
    const items = [1, 2, 3, 4, 5, 6].map((id) => actionItem({ id, title: `Request ${id}` }));
    const { unmount } = await renderOverview(overview({ needs_action: { total: 6, items } }));
    expect(panel('Needs your action').getAllByRole('listitem')).toHaveLength(6);
    expect(panel('Needs your action').getAllByRole('link', { name: 'View all 6 waiting requests' })).toHaveLength(1);
    unmount();

    await renderOverview(overview({ needs_action: { total: 7, items } }));
    expect(panel('Needs your action').getByText('View all 7 waiting requests')).toHaveAttribute('href', '/procurement/requests?status=SUBMITTED');
  });

  // Local calendar days, not blocks of 24 hours. Los Angeles is UTC-8, and UTC-7 from 8 March to 1 November 2026.
  it.each([
    ['earlier today', NOW, '2026-12-17T08:00:00Z', 'Today', 'Today'],
    ['yesterday evening, 5 hours ago', NOW, '2026-12-17T07:00:00Z', '1 day', 'Waiting 1 day'],
    ['yesterday morning', NOW, '2026-12-16T09:00:00Z', '1 day', 'Waiting 1 day'],
    ['the evening before yesterday', NOW, '2026-12-16T07:30:00Z', '2 days', 'Waiting 2 days'],
    ['tomorrow by the server clock, 20 seconds ahead at midnight', '2026-12-17T07:59:50Z', '2026-12-17T08:00:10Z', 'Today', 'Today'],
    ['yesterday, a 23-hour day', '2026-03-09T16:00:00Z', '2026-03-08T16:00:00Z', '1 day', 'Waiting 1 day'],
    ['two days ago, across the 23-hour day', '2026-03-09T16:00:00Z', '2026-03-08T07:30:00Z', '2 days', 'Waiting 2 days'],
    ['24 hours ago, still today: a 25-hour day', '2026-11-02T07:30:00Z', '2026-11-01T07:30:00Z', 'Today', 'Today'],
    ['two days ago, across the 25-hour day', '2026-11-02T08:30:00Z', '2026-11-01T06:30:00Z', '2 days', 'Waiting 2 days'],
  ])('counts the days a request has waited: %s', async (_label, now, waiting_since, procurementText, managerText) => {
    vi.setSystemTime(new Date(now));
    const { unmount } = await renderOverview(overview({ needs_action: { total: 1, items: [actionItem({ waiting_since })] } }));
    expect(panel('Needs your action').getByText(procurementText, { exact: true })).toBeInTheDocument();
    unmount();

    const item = actionItem({ waiting_since, status: 'PENDING_APPROVAL', selected_amount: '1.00' });
    await renderOverview(overview({ needs_action: { total: 1, items: [item] } }), 'MANAGER');
    expect(panel('Needs your action').getByText(managerText, { exact: true })).toBeInTheDocument();
  });

  it('shows amounts exactly as sent, with grouped thousands, one row per currency and no total', async () => {
    await renderOverview(
      overview({
        approved_value: [
          { currency: 'CHF', total_amount: '999.90' },
          { currency: 'EUR', total_amount: '123456789012345678901.99' }, // beyond what a JS number can hold
          { currency: 'GBP', total_amount: '1000.00' },
          { currency: 'USD', total_amount: '1234567.05' },
        ],
      }),
    );

    // The whole panel: anything added to it, such as a total, fails here.
    expect(screen.getByRole('region', { name: 'Approved value' }).textContent).toBe(
      'Approved value' + 'CHF999.90' + 'EUR123,456,789,012,345,678,901.99' + 'GBP1,000.00' + 'USD1,234,567.05' + 'All time',
    );
  });

  it('shows a very large recommended amount exactly', async () => {
    const item = actionItem({ status: 'PENDING_APPROVAL', currency: 'USD', selected_amount: '90071992547409931.10' });
    await renderOverview(overview({ needs_action: { total: 1, items: [item] } }), 'MANAGER');

    expect(screen.getByRole('link', { name: /Laptops/ })).toHaveTextContent('90,071,992,547,409,931.10 USD');
  });

  it('warns about requests without a Manager only when there are some', async () => {
    const { unmount } = await renderOverview(overview({ unassigned_pending: 0 }));
    expect(screen.queryByText(/without a Manager/)).not.toBeInTheDocument();
    unmount();

    await renderOverview(overview({ unassigned_pending: 1 }));
    expect(figure('With Managers')).toHaveTextContent('1 without a Manager');
  });

  it('counts up for the eye only: the final value is readable from the start', async () => {
    vi.stubGlobal('matchMedia', () => ({ matches: false }));
    vi.stubGlobal('requestAnimationFrame', () => 1); // the first frame never comes
    vi.stubGlobal('cancelAnimationFrame', () => undefined);
    await renderOverview(overview());

    const value = figure('With Managers')!;
    expect(within(value as HTMLElement).getByText('8')).not.toHaveAttribute('aria-hidden');
    expect(within(value as HTMLElement).getByText('0')).toHaveAttribute('aria-hidden', 'true');
  });

  describe('requests over time', () => {
    it('names the UTC months correctly in a time zone west of UTC', async () => {
      expect(new Date(NOW).getTimezoneOffset()).toBe(480); // the zone above is really in use
      await renderOverview(overview());

      expect(months()).toEqual([
        'January 2026', 'February 2026', 'March 2026', 'April 2026', 'May 2026', 'June 2026',
        'July 2026', 'August 2026', 'September 2026', 'October 2026', 'November 2026', 'December 2026, so far',
      ]);
      const axis = [...plot().querySelectorAll('[data-shown="true"] text')].map((label) => label.textContent);
      expect(axis.slice(-12)).toEqual(['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec']);
    });

    it('switches between 12 and 6 months, with the totals and the data table, without loading again', async () => {
      await renderOverview(overview());
      const chart = panel('Requests over time');
      const six = within(chart.getByRole('group', { name: 'Period' })).getByRole('button', { name: '6M, last 6 months' });
      const twelve = within(chart.getByRole('group', { name: 'Period' })).getByRole('button', { name: '12M, last 12 months' });
      const summary = () => chart.getByText(/submitted in/).textContent;

      expect(twelve).toHaveAttribute('aria-pressed', 'true');
      expect(six).toHaveAttribute('aria-pressed', 'false');
      expect(summary()).toBe('42 submitted in 12 months · 37 decided');
      expect(months()).toHaveLength(12);

      await userEvent.click(six);
      expect(six).toHaveAttribute('aria-pressed', 'true');
      expect(twelve).toHaveAttribute('aria-pressed', 'false');
      expect(summary()).toBe('27 submitted in 6 months · 25 decided');
      expect(screen.getByRole('table', { name: 'Requests over time, last 6 months' })).toBeInTheDocument();
      expect(months()).toEqual(['July 2026', 'August 2026', 'September 2026', 'October 2026', 'November 2026', 'December 2026, so far']);
      const rows = within(screen.getByRole('table')).getAllByRole('row');
      expect(within(rows[1]).getAllByRole('cell').map((cell) => cell.textContent)).toEqual(['3', '2', '1']); // July

      await userEvent.click(twelve);
      expect(months()).toHaveLength(12);
      expect(api.getOverview).toHaveBeenCalledTimes(1);
    });

    it('says when only the shorter period is empty', async () => {
      await renderOverview(
        overview({ monthly: overview().monthly.map((m, i) => (i < 6 ? m : { ...m, submitted: 0, approved: 0, rejected: 0 })) }),
      );
      expect(screen.queryByText('No requests in this period.')).not.toBeInTheDocument();

      await userEvent.click(screen.getByRole('button', { name: '6M, last 6 months' }));
      expect(screen.getByText('No requests in this period.')).toBeInTheDocument();
    });

    it('reads each month with the keyboard, and stops at both ends', async () => {
      await renderOverview(overview());
      expect(plot()).toHaveAccessibleName(
        'Requests over time, last 12 months: 42 submitted, 37 decided. Use the arrow keys to read each month.',
      );

      await userEvent.tab();
      while (document.activeElement !== plot() && document.activeElement !== document.body) await userEvent.tab();
      expect(plot()).toHaveFocus();
      expect(tooltip()).toBeEmptyDOMElement();

      await userEvent.keyboard('{ArrowLeft}');
      expect(tooltip()).toHaveTextContent('December 2026, so farSubmitted2Approved1Rejected2');
      await userEvent.keyboard('{ArrowLeft}');
      expect(tooltip()).toHaveTextContent('November 2026Submitted7Approved5Rejected1');
      await userEvent.keyboard('{ArrowRight}{ArrowRight}');
      expect(tooltip()).toHaveTextContent('December 2026');
      await userEvent.keyboard('{Home}');
      expect(tooltip()).toHaveTextContent('January 2026Submitted1Approved0Rejected0');
      await userEvent.keyboard('{ArrowLeft}');
      expect(tooltip()).toHaveTextContent('January 2026');
      await userEvent.keyboard('{ArrowRight}');
      expect(tooltip()).toHaveTextContent('February 2026');
      await userEvent.keyboard('{End}');
      expect(tooltip()).toHaveTextContent('December 2026');

      await userEvent.keyboard('{Escape}');
      expect(tooltip()).toBeEmptyDOMElement();
      expect(plot()).toHaveFocus();

      await userEvent.keyboard('{End}');
      await userEvent.tab();
      expect(tooltip()).toBeEmptyDOMElement(); // closes when focus leaves
    });

    it.each(['altKey', 'ctrlKey', 'metaKey'])('leaves browser shortcuts alone (%s)', async (modifier) => {
      await renderOverview(overview());
      plot().focus();

      for (const key of ['ArrowLeft', 'ArrowRight', 'Home', 'End']) {
        // fireEvent returns false when the event was prevented.
        expect(fireEvent.keyDown(plot(), { key, [modifier]: true })).toBe(true);
      }
      expect(tooltip()).toBeEmptyDOMElement();
      expect(fireEvent.keyDown(plot(), { key: 'ArrowLeft' })).toBe(false); // without it, the chart takes the key
      expect(tooltip()).not.toBeEmptyDOMElement();
    });

    it('never draws a line below zero or above its highest month', async () => {
      const spikes = [0, 9, 0, 0, 1, 9, 8, 0, 0, 3, 9, 0];
      const { container } = await renderOverview(
        overview({ monthly: overview().monthly.map((m, i) => ({ ...m, submitted: spikes[i], approved: spikes[11 - i], rejected: 0 })) }),
      );

      for (const line of container.querySelectorAll('.chart-submitted, .chart-decided')) {
        // Every "x,y" of the path, control points included: a Bézier curve stays inside them.
        const path = [...line.getAttribute('d')!.matchAll(/(-?[\d.e-]+),(-?[\d.e-]+)/g)].map((m) => Number(m[2]));
        const onMonths = path.filter((_, i) => i % 3 === 0);
        expect(Math.max(...path)).toBeLessThanOrEqual(Math.max(...onMonths) + 1e-6); // y grows downwards
        expect(Math.min(...path)).toBeGreaterThanOrEqual(Math.min(...onMonths) - 1e-6);
      }
      expect(container.querySelectorAll('.chart-submitted').length).toBeGreaterThan(0);
    });
  });
});
