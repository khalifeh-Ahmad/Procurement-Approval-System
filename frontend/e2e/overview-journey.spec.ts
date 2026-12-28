import { expect, test, type Page } from '@playwright/test';
import type { Overview } from '../src/lib/api/types';
import { ApiSession, accounts, managerId, managerNames } from './support/api';
import { logIn, unique } from './support/ui';

// The test database accumulates requests, so no figure is a fixed number: each is compared with the
// response the page itself received, and that response with the one from before the test's own request.

/** Through the API: a submitted request; with `forward`, also quoted at 12345.60 EUR (two approvals) and sent to Dev Manager, then Dev Manager Two. */
async function arrangeRequest(title: string, { forward }: { forward: boolean }): Promise<number> {
  const employee = await ApiSession.login(accounts.employee);
  const procurement = await ApiSession.login(accounts.procurement);
  try {
    const created = await employee.call('POST', '/api/requests', {
      title,
      justification: 'Needed for the new office.',
      currency: 'EUR',
      items: [{ description: 'Desk lamp', quantity: 5 }],
    });
    const id: number = created.data.id;
    await employee.call('POST', `/api/requests/${id}/submit`);
    if (!forward) return id;

    const supplier = await procurement.call('POST', '/api/suppliers', { name: unique('Lamp Co') });
    const quoted = await procurement.call('POST', `/api/requests/${id}/quotations`, {
      supplier_id: supplier.data.id,
      total_amount: '12345.60',
      currency: 'EUR',
    });
    await procurement.call('POST', `/api/requests/${id}/forward`, {
      selected_quotation_id: quoted.data.quotations[0].id,
      recommendation_reason: 'Only offer.',
      expected_quotation_revision: quoted.data.quotation_revision,
      assigned_manager_id: await managerId(procurement, managerNames.manager),
      second_manager_id: await managerId(procurement, managerNames.manager2),
    });
    return id;
  } finally {
    await Promise.all([employee.dispose(), procurement.dispose()]);
  }
}

async function overviewFromApi(email: string): Promise<Overview> {
  const session = await ApiSession.login(email);
  try {
    return (await session.call('GET', '/api/overview')).data;
  } finally {
    await session.dispose();
  }
}

/** Logs in on the current page and returns the body of the /api/overview call the landing page makes. */
async function landOnOverview(page: Page, email: string): Promise<Overview> {
  const response = page.waitForResponse((r) => new URL(r.url()).pathname === '/api/overview' && r.request().method() === 'GET');
  await logIn(page, email);
  return (await (await response).json()).data;
}

const digits = (text: string) => text.replaceAll(',', '');

/** Every figure on the page is the one in the response. */
async function expectFigures(page: Page, overview: Overview) {
  const { status_counts: counts, monthly } = overview;
  const figure = (label: string) => page.locator('dl.figures > div', { hasText: label }).locator('dd');
  const month = monthly[monthly.length - 1];

  await expect(figure('Waiting for you')).toHaveText(String(overview.needs_action.total));
  const chip = overview.unassigned_pending > 0 ? `${overview.unassigned_pending} without a Manager` : '';
  await expect(figure('With Managers')).toHaveText(`${counts.PENDING_APPROVAL}${chip}`);
  await expect(figure('Decided this month')).toHaveText(String(month.approved + month.rejected));

  const mix = page.getByRole('region', { name: 'Status mix' }).getByRole('listitem');
  await expect(mix).toHaveText([
    new RegExp(`^Submitted ${counts.SUBMITTED} \\d+%$`),
    new RegExp(`^Pending approval ${counts.PENDING_APPROVAL} \\d+%$`),
    new RegExp(`^Approved ${counts.APPROVED} \\d+%$`),
    new RegExp(`^Rejected ${counts.REJECTED} \\d+%$`),
  ]);

  const rows = page.getByRole('table', { name: 'Requests over time, last 12 months' }).getByRole('row');
  await expect(rows).toHaveCount(monthly.length + 1);
  for (const [i, { submitted, approved, rejected }] of monthly.entries()) {
    await expect(rows.nth(i + 1).getByRole('cell')).toHaveText([submitted, approved, rejected].map(String));
  }

  const values = page.getByRole('region', { name: 'Approved value' });
  expect(await values.locator('dt').allTextContents()).toEqual(overview.approved_value.map((v) => v.currency));
  expect((await values.locator('dd').allTextContents()).map(digits)).toEqual(overview.approved_value.map((v) => v.total_amount));

  const cards = page.getByRole('region', { name: 'Needs your action' }).getByRole('listitem');
  await expect(cards).toHaveCount(overview.needs_action.items.length);
  for (const [i, item] of overview.needs_action.items.entries()) {
    await expect(cards.nth(i)).toContainText(item.title!);
    await expect(cards.nth(i)).toContainText(item.owner.name);
  }
}

test('Procurement lands on the Overview, sees the API’s figures and opens a waiting request', async ({ page }) => {
  const before = await overviewFromApi(accounts.procurement);
  await arrangeRequest(unique('Desk lamps'), { forward: false });

  await page.goto('/login');
  const overview = await landOnOverview(page, accounts.procurement);
  await expect(page).toHaveURL(/\/procurement$/);
  await expect(page.getByRole('heading', { level: 1, name: 'Procurement Overview' })).toBeVisible();
  const nav = page.getByRole('navigation', { name: 'Main' });
  await expect(nav.locator('[aria-current="page"]')).toHaveText('Overview');

  expect(overview.needs_action.total).toBe(before.needs_action.total + 1);
  expect(overview.status_counts.SUBMITTED).toBe(before.status_counts.SUBMITTED + 1);
  await expectFigures(page, overview);

  const [first] = overview.needs_action.items;
  await page.getByRole('region', { name: 'Needs your action' }).getByRole('listitem').first().getByRole('link').click();
  await expect(page).toHaveURL(new RegExp(`/procurement/requests/${first.id}$`));
  await expect(page.getByRole('heading', { level: 1 })).toHaveText(first.title!);
  await expect(nav.locator('[aria-current="page"]')).toHaveText('Requests'); // a detail page belongs to Requests
});

test('Manager lands on the Overview, sees the API’s figures and opens a waiting request', async ({ page }) => {
  const before = await overviewFromApi(accounts.manager);
  const beforeOther = await overviewFromApi(accounts.manager2);
  await arrangeRequest(unique('Desk lamps'), { forward: true });

  await page.goto('/login');
  const overview = await landOnOverview(page, accounts.manager);
  await expect(page).toHaveURL(/\/manager$/);
  await expect(page.getByRole('heading', { level: 1, name: 'Approvals Overview' })).toBeVisible();
  const nav = page.getByRole('navigation', { name: 'Main' });
  await expect(nav.locator('[aria-current="page"]')).toHaveText('Overview');

  // Waiting is personal (this Manager's level; the second Manager's turn has not come); the other figures are not.
  expect(overview.needs_action.total).toBe(before.needs_action.total + 1);
  const other = await overviewFromApi(accounts.manager2);
  expect(other.needs_action.total).toBe(beforeOther.needs_action.total);
  expect(other.status_counts).toEqual(overview.status_counts);
  await expectFigures(page, overview);

  const [first] = overview.needs_action.items;
  const card = page.getByRole('region', { name: 'Needs your action' }).getByRole('listitem').first().getByRole('link');
  expect(digits(await card.innerText())).toContain(`${first.selected_amount} ${first.currency}`);
  await card.click();
  await expect(page).toHaveURL(new RegExp(`/manager/requests/${first.id}$`));
  await expect(page.getByRole('heading', { level: 1 })).toHaveText(first.title!);
  await expect(page.getByRole('form', { name: 'Approve' })).toBeVisible();
  await expect(nav.locator('[aria-current="page"]')).toHaveText('Requests');
});

test('An Employee is sent away from both Overviews and gets no figures', async ({ page }) => {
  const calls: string[] = [];
  page.on('request', (r) => {
    if (new URL(r.url()).pathname === '/api/overview') calls.push(r.url());
  });

  await page.goto('/procurement');
  await expect(page).toHaveURL(/\/login\?next=%2Fprocurement$/);
  await logIn(page, accounts.employee);
  await expect(page).toHaveURL(/\/requests$/);
  await expect(page.getByRole('heading', { name: 'My requests' })).toBeVisible();

  for (const path of ['/procurement', '/manager']) {
    await page.goto(path);
    await expect(page).toHaveURL(/localhost:\d+\/requests$/);
    await expect(page.getByRole('heading', { name: 'My requests' })).toBeVisible();
  }
  await expect(page.getByRole('navigation', { name: 'Main' })).toHaveCount(0);
  expect(calls).toEqual([]);

  // The API, not the screen, is what refuses.
  await expect(overviewFromApi(accounts.employee)).rejects.toThrow(/→ 403.*FORBIDDEN_ROLE/);
});

test.describe('on a phone', () => {
  test.use({ viewport: { width: 375, height: 812 }, hasTouch: true, isMobile: true });

  test('a tap on the chart shows that month and a tap elsewhere closes it', async ({ page }) => {
    await arrangeRequest(unique('Desk lamps'), { forward: false }); // so the chart has something to show

    await page.goto('/login');
    const { monthly } = await landOnOverview(page, accounts.procurement);
    const plot = page.getByRole('group', { name: /^Requests over time/ });
    const tooltip = plot.locator('[aria-live]');
    const rowNames = page.getByRole('table', { name: /^Requests over time/ }).getByRole('rowheader');
    await plot.scrollIntoViewIfNeeded();
    await expect(tooltip).toBeEmpty();

    // The right and left ends of the plot: the current month, then the oldest one.
    const { width, height } = (await plot.boundingBox())!;
    for (const [x, index] of [[width - 4, monthly.length - 1], [40, 0]]) {
      await plot.tap({ position: { x, y: height / 2 } });
      const { submitted, approved, rejected } = monthly[index];
      await expect(tooltip.locator('p')).toHaveText(await rowNames.nth(index).innerText());
      await expect(tooltip.locator('dd')).toHaveText([submitted, approved, rejected].map(String));
    }

    await page.getByRole('heading', { name: 'Requests over time' }).tap();
    await expect(tooltip).toBeEmpty();
  });
});
