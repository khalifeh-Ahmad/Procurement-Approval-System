import { expect, test, type Page } from '@playwright/test';
import {
  accounts,
  amountLeaving,
  arrangeQuoted,
  as,
  cents,
  eurBudget,
  managerNames,
  PLENTY,
  setAvailable,
} from './support/api';
import { logIn, logOut, openAs, recordPosts, unique } from './support/ui';

// Two requests compete for one budget. The test database survives between runs and nothing here releases an approved
// amount (only a cancelled order does), so what is reserved and approved at the start is read, never assumed; only what
// is available is set.

const badge = (page: Page) => page.locator('.badge').first();
const panel = (page: Page) => page.getByRole('region', { name: 'Budget', exact: true });
const forwardForm = (page: Page) => page.getByRole('form', { name: 'Forward to the Manager' });
const marks = (page: Page) => page.getByText('Over available budget');

/** Whole cents as the screens show them: 1,234.50. */
const shown = (amount: number) => (amount / 100).toLocaleString('en-US', { minimumFractionDigits: 2 });

/** The panel's figures: available as given, the three rows in whole cents. */
async function expectPanel(page: Page, available: string, rows: { allocated: number; reserved: number; approved: number }) {
  await expect(panel(page)).toContainText(`EUR ${available} available`);
  for (const [label, amount] of [['Allocated', rows.allocated], ['Reserved', rows.reserved], ['Approved', rows.approved]] as const) {
    await expect(panel(page)).toContainText(new RegExp(`${label}\\s*(EUR\\s)?${shown(amount)}`));
  }
}

async function fillForward(page: Page, amount: string, manager: string, reason: string) {
  const forward = forwardForm(page);
  await forward.getByRole('radio', { name: `— ${amount} EUR` }).check();
  await forward.getByLabel('Recommendation reason').fill(reason);
  await forward.getByLabel('Manager who decides').selectOption({ label: manager });
}

// Also after a failure half way: the other specs need a budget with room.
test.afterEach(() => setAvailable(PLENTY));

test('Two requests compete for one budget: the second is refused, and goes through once the first is rejected', async ({ page, browser }) => {
  test.slow(); // seven browser logins, one after the other: a long story, not a slow screen

  const year = new Date().getUTCFullYear();
  const supplierA = unique('Laptop Co');
  const supplierB = unique('Forklift Co');
  const a = await arrangeQuoted(unique('Laptops'), ['8400.00'], supplierA);
  const b = await arrangeQuoted(unique('Forklift service'), ['9800.00'], supplierB);

  // 1. Finance changes the amount so that exactly EUR 12,500.00 is available.
  const before = await as(accounts.finance, eurBudget);
  const amount = amountLeaving(before, '12500.00');
  const start = { allocated: cents(amount), reserved: cents(before.reserved_amount), approved: cents(before.approved_amount) };
  const budgetName = `Operations, ${year}, EUR`;
  const figures = page.getByRole('region', { name: 'Figures' });

  await openAs(page, accounts.finance, '/finance');
  await page.getByRole('link', { name: budgetName }).click();
  const change = page.getByRole('form', { name: 'Change the amount' });
  await change.getByLabel('New allocated amount (EUR)').fill(amount);
  await change.getByLabel('Reason').fill('Browser test: room for one of two requests.');
  await change.getByRole('button', { name: 'Change amount' }).click();
  await expect(page.getByRole('status')).toContainText(`to EUR ${shown(start.allocated)}.`);
  await expect(figures).toContainText('EUR 12,500.00 available');
  await logOut(page);

  // 2. Two Procurement screens side by side. Each quotation fits, and both forms are filled in.
  const otherContext = await browser.newContext();
  const other = await otherContext.newPage();
  await openAs(page, accounts.procurement, `/procurement/requests/${a}`);
  await openAs(other, accounts.procurement, `/procurement/requests/${b}`);
  for (const screen of [page, other]) {
    await expectPanel(screen, '12,500.00', start);
    await expect(panel(screen)).toContainText(`Operations · ${year} · EUR`);
    await expect(panel(screen)).toContainText('Forwarding reserves the whole amount of the selected quotation in this budget.');
    await expect(marks(screen)).toHaveCount(0);
  }
  await fillForward(page, '8400.00', managerNames.manager, 'In stock.');
  await fillForward(other, '9800.00', managerNames.manager2, 'Includes the yearly inspection.');

  // 3. The first is forwarded and reserves its amount.
  await forwardForm(page).getByRole('button', { name: 'Forward to Manager' }).click();
  await expect(badge(page)).toHaveText('Pending approval');
  await expectPanel(page, '4,100.00', { ...start, reserved: start.reserved + 840000 });
  await expect(panel(page)).toContainText('EUR 8,400.00 is reserved for this request and already taken off the available amount.');
  await expect(panel(page)).not.toContainText('Rejecting releases it'); // Procurement does not decide
  await logOut(page);

  // 4. The second still shows the old figures. It is refused, the figures reload, and nothing typed is lost.
  await expect(panel(other)).toContainText('EUR 12,500.00 available');
  const posts = recordPosts(other, /\/forward$/);
  const forward = forwardForm(other);
  await forward.getByRole('button', { name: 'Forward to Manager' }).click();

  await expect(forward.getByRole('group', { name: 'Recommended quotation' })).toHaveAccessibleDescription(
    `EUR 9800.00 is more than the EUR 4100.00 available to Operations in ${year}.`,
  );
  await expectPanel(other, '4,100.00', { ...start, reserved: start.reserved + 840000 });
  await expect(other.getByRole('region', { name: 'Quotations' }).getByRole('row', { name: new RegExp(supplierB) })).toContainText('Over available budget');
  const choice = forward.getByRole('radio', { name: /— 9800\.00 EUR.*Over available budget/ });
  await expect(choice).toBeChecked();
  await expect(forward.getByLabel('Recommendation reason')).toHaveValue('Includes the yearly inspection.');
  await expect(forward.getByLabel('Manager who decides').locator('option:checked')).toHaveText(managerNames.manager2);
  await expect(badge(other)).toHaveText('Submitted');
  await other.waitForLoadState('networkidle');
  expect(posts).toHaveLength(1); // nothing is resent on its own

  // 5. The first request's Manager sees what a decision does to the budget, and rejects: the amount is released.
  await openAs(page, accounts.manager, `/manager/requests/${a}`);
  await expectPanel(page, '4,100.00', { ...start, reserved: start.reserved + 840000 });
  await expect(panel(page)).toContainText('EUR 8,400.00 is reserved for this request and already taken off the available amount.');
  await expect(panel(page)).toContainText('Approving keeps it as an approved commitment. Rejecting releases it.');
  const reject = page.getByRole('form', { name: 'Reject' });
  await reject.getByLabel('Reason for rejecting').fill('Please use the spare laptops.');
  await reject.getByRole('button', { name: 'Reject' }).click();
  await expect(badge(page)).toHaveText('Rejected');
  await expectPanel(page, '12,500.00', start);
  await expect(panel(page)).toContainText('EUR 8,400.00 was released when this request was rejected. The figures no longer include it.');
  await logOut(page);

  // 6. The second is sent again from the page still open, as it is: now it fits.
  await forward.getByRole('button', { name: 'Forward to Manager' }).click();
  await expect(badge(other)).toHaveText('Pending approval');
  await expectPanel(other, '2,700.00', { ...start, reserved: start.reserved + 980000 });
  await expect(marks(other)).toHaveCount(0);
  expect(posts).toHaveLength(2);
  expect(posts[1]).toEqual(posts[0]);
  await otherContext.close();

  // 7. Its Manager approves: the amount moves from reserved to approved, and available does not change.
  await openAs(page, accounts.manager2, `/manager/requests/${b}`);
  await expect(panel(page)).toContainText('EUR 9,800.00 is reserved for this request and already taken off the available amount.');
  await page.getByRole('form', { name: 'Approve' }).getByRole('button', { name: 'Approve' }).click();
  await expect(badge(page)).toHaveText('Approved');
  await expectPanel(page, '2,700.00', { ...start, approved: start.approved + 980000 });
  await expect(panel(page)).toContainText('EUR 9,800.00 is approved for this request and already taken off the available amount.');
  await logOut(page);

  // 8. Finance sees the same, in the list and on the budget.
  await logIn(page, accounts.finance);
  await expect(page).toHaveURL(/\/finance$/);
  const link = page.getByRole('link', { name: budgetName });
  await expect(page.getByRole('row').filter({ has: link }).getByRole('cell').last()).toHaveText('2,700.00');
  await link.click();
  await expect(figures).toContainText('EUR 2,700.00 available');
  await logOut(page);

  // 9. The Employee learns the outcomes and nothing about a budget, on the page or in the response behind it.
  await openAs(page, accounts.employee, '/requests');
  for (const [id, outcome, supplier] of [[a, 'Rejected', supplierA], [b, 'Approved', supplierB]] as const) {
    const response = page.waitForResponse((r) => new URL(r.url()).pathname === `/api/requests/${id}` && r.request().method() === 'GET');
    await page.goto(`/requests/${id}`);
    const body = await (await response).text();
    await expect(badge(page)).toHaveText(outcome);
    await expect(page.getByRole('region', { name: 'History' })).toBeVisible();
    const text = await page.locator('main').innerText();

    for (const seen of [body, text]) {
      expect(seen).not.toMatch(/budget|department|Operations/i);
      expect(seen).not.toContain(supplier);
      for (const money of ['8400.00', '9800.00', '12500.00', '4100.00', '2700.00', '8,400', '9,800', '12,500', '4,100', '2,700']) {
        expect(seen).not.toContain(money);
      }
    }
  }
});
