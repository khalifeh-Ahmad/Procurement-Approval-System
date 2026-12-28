import { expect, test, type Page } from '@playwright/test';
import { ApiSession, accounts, managerId, managerNames } from './support/api';
import { logIn, openRequests, unique } from './support/ui';

const VISIBLE = /Visible to the requester\. Do not include supplier names, amounts, budget figures or the recommendation\./;
const badge = (page: Page) => page.locator('.badge').first();

/** Through the API: a request submitted by the Employee, quoted and forwarded by Procurement to `assignee`. */
async function arrangePending(title: string, assignee: string = managerNames.manager) {
  const employee = await ApiSession.login(accounts.employee);
  const procurement = await ApiSession.login(accounts.procurement);
  try {
    const created = await employee.call('POST', '/api/requests', {
      title,
      justification: 'The old printer broke.',
      currency: 'EUR',
      items: [{ description: 'Laser printer', quantity: 1 }],
    });
    const id: number = created.data.id;
    await employee.call('POST', `/api/requests/${id}/submit`);
    const supplier = await procurement.call('POST', '/api/suppliers', { name: unique('Print Co') });
    const quoted = await procurement.call('POST', `/api/requests/${id}/quotations`, {
      supplier_id: supplier.data.id,
      total_amount: '420.00',
      currency: 'EUR',
    });
    await procurement.call('POST', `/api/requests/${id}/forward`, {
      selected_quotation_id: quoted.data.quotations[0].id,
      recommendation_reason: 'Only offer, in stock.',
      expected_quotation_revision: quoted.data.quotation_revision,
      assigned_manager_id: await managerId(procurement, assignee),
      second_manager_id: null,
    });
    return id;
  } finally {
    await Promise.all([employee.dispose(), procurement.dispose()]);
  }
}

test('Employee submits → Procurement forwards → Manager rejects → Employee sees the result', async ({ page }) => {
  const title = unique('Standing desks');
  const supplier = unique('Desk Depot');

  // 1. Employee creates and submits a request in the browser.
  await page.goto('/requests/new');
  await logIn(page, accounts.employee);
  await page.getByLabel('Title').fill(title);
  await page.getByLabel('Justification').fill('Back problems in the team.');
  await page.getByLabel('Currency').selectOption('EUR');
  await page.getByLabel('Item 1 description').fill('Standing desk');
  await page.getByLabel('Quantity').fill('3');
  await page.getByRole('button', { name: 'Save draft' }).click();
  await expect(page.getByText('Draft saved.')).toBeVisible();
  await page.getByRole('button', { name: 'Save and submit' }).click();
  await expect(page.locator('.badge')).toHaveText('Submitted');
  const id = page.url().match(/\/requests\/(\d+)$/)![1];
  await page.getByRole('button', { name: 'Log out' }).click();
  await expect(page).toHaveURL(/\/login$/);

  // 2. Procurement adds a supplier and a quotation, then forwards, in the browser.
  await logIn(page, accounts.procurement);
  await expect(page).toHaveURL(/\/procurement$/);
  await page.goto('/procurement/suppliers');
  const addSupplier = page.getByRole('form', { name: 'Add a supplier' });
  await addSupplier.getByLabel('Name').fill(supplier);
  await addSupplier.getByRole('button', { name: 'Add supplier' }).click();
  await expect(page.getByRole('status')).toHaveText(`Supplier “${supplier}” added.`);

  await page.goto(`/procurement/requests/${id}`);
  await page.getByRole('button', { name: 'Add quotation' }).click();
  const quotation = page.getByRole('form', { name: 'Add a quotation' });
  await quotation.getByLabel('Find supplier').fill(supplier);
  await expect(quotation.getByRole('option', { name: supplier })).toHaveCount(1);
  await quotation.getByLabel('Supplier', { exact: true }).selectOption({ label: supplier });
  await quotation.getByLabel('Total amount').fill('1799.9');
  await quotation.getByRole('button', { name: 'Add quotation' }).click();
  await expect(quotation).toHaveCount(0);
  const forward = page.getByRole('form', { name: 'Forward to the Manager' });
  await forward.getByLabel(new RegExp(supplier)).check();
  await forward.getByLabel('Recommendation reason').fill('Best price for 3 desks.');
  await forward.getByLabel('Manager who decides').selectOption({ label: 'Dev Manager' });
  await forward.getByRole('button', { name: 'Forward to Manager' }).click();
  await expect(badge(page)).toHaveText('Pending approval');
  await page.getByRole('button', { name: 'Log out' }).click();
  await expect(page).toHaveURL(/\/login$/);

  // 3. The Manager lands on the Overview, goes to their own requests awaiting a decision and opens this one.
  await logIn(page, accounts.manager);
  await expect(page).toHaveURL(/\/manager$/);
  await openRequests(page);
  await expect(page).toHaveURL(/\/manager\/requests$/);
  await expect(page.getByLabel('Status')).toHaveValue('PENDING_APPROVAL');
  await expect(page.getByLabel('Manager', { exact: true })).toHaveValue('actionable');
  await page.getByRole('link', { name: new RegExp(title) }).click();
  await expect(page).toHaveURL(new RegExp(`/manager/requests/${id}$`));

  const recommendation = page.getByRole('region', { name: 'Procurement recommendation' });
  await expect(recommendation).toContainText(`${supplier} — 1799.90 EUR`);
  await expect(recommendation).toContainText('Best price for 3 desks.');
  await expect(recommendation).toContainText('Dev Procurement');
  await expect(page.getByRole('region', { name: 'Quotations' }).getByRole('row', { name: new RegExp(`${supplier}.*Selected`) })).toBeVisible();
  await expect(page.getByRole('region', { name: 'Quotations' }).getByRole('button')).toHaveCount(0);

  const approve = page.getByRole('form', { name: 'Approve' });
  const reject = page.getByRole('form', { name: 'Reject' });
  await expect(approve.getByLabel('Comment (optional)')).toHaveAccessibleDescription(VISIBLE);
  await expect(reject.getByLabel('Reason for rejecting')).toHaveAccessibleDescription(VISIBLE);

  // A blank reason is the API's 422, shown next to the field; nothing is decided.
  await reject.getByLabel('Reason for rejecting').fill('   ');
  await reject.getByRole('button', { name: 'Reject' }).click();
  await expect(reject.getByLabel('Reason for rejecting')).toHaveAttribute('aria-invalid', 'true');
  await expect(badge(page)).toHaveText('Pending approval');

  await reject.getByLabel('Reason for rejecting').fill('Not in this quarter’s budget. Please ask again in January.');
  await reject.getByRole('button', { name: 'Reject' }).click();

  // 4. Final state, read-only, and it stays that way after a reload.
  await expect(badge(page)).toHaveText('Rejected');
  const decision = page.getByRole('region', { name: 'Rejected' });
  await expect(decision).toContainText('Decided by Dev Manager');
  await expect(decision.getByTestId('decision-note')).toHaveText('Not in this quarter’s budget. Please ask again in January.');
  await expect(page.getByRole('form', { name: /Approve|Reject/ })).toHaveCount(0);
  await page.reload();
  await expect(page.getByRole('region', { name: 'Rejected' })).toBeVisible();
  await expect(page.getByRole('form', { name: /Approve|Reject/ })).toHaveCount(0);

  // 5. The Employee sees the outcome and the reason, and still no Procurement data.
  await page.getByRole('button', { name: 'Log out' }).click();
  await expect(page).toHaveURL(/\/login$/);
  await page.goto(`/requests/${id}`);
  await logIn(page, accounts.employee);
  await expect(page.locator('.badge')).toHaveText('Rejected');
  await expect(page.getByTestId('decision-note')).toHaveText('Not in this quarter’s budget. Please ask again in January.');
  await expect(page.getByRole('region', { name: 'History' })).toContainText('Rejected');
  await expect(page.getByText(supplier)).toHaveCount(0);
  await expect(page.getByText('1799.90')).toHaveCount(0);
  await expect(page.getByText('Best price')).toHaveCount(0);
  await expect(page.getByText('Dev Manager')).toHaveCount(0);
});

test('Manager approves with a comment; the Employee sees the approval', async ({ page }) => {
  const title = unique('Printer');
  const id = await arrangePending(title);

  await page.goto(`/manager/requests/${id}`);
  await logIn(page, accounts.manager);
  const approve = page.getByRole('form', { name: 'Approve' });
  await approve.getByLabel('Comment (optional)').fill('OK, order this week.');
  await approve.getByRole('button', { name: 'Approve' }).click();
  await expect(badge(page)).toHaveText('Approved');
  await expect(page.getByRole('region', { name: 'Approved' }).getByTestId('decision-note')).toHaveText('OK, order this week.');

  await page.getByRole('button', { name: 'Log out' }).click();
  await expect(page).toHaveURL(/\/login$/);
  await page.goto(`/requests/${id}`);
  await logIn(page, accounts.employee);
  await expect(page.locator('.badge')).toHaveText('Approved');
  await expect(page.getByTestId('decision-note')).toHaveText('OK, order this week.');
});

test('Stale screen: another Manager decides first; the page shows their decision and sends nothing else', async ({ page }) => {
  const id = await arrangePending(unique('Headsets'));

  await page.goto(`/manager/requests/${id}`);
  await logIn(page, accounts.manager);
  const approve = page.getByRole('form', { name: 'Approve' });
  await approve.getByLabel('Comment (optional)').fill('Looks fine.');

  // Meanwhile, another Manager session rejects the request.
  const other = await ApiSession.login(accounts.manager);
  try {
    await other.call('POST', `/api/requests/${id}/reject`, { reason: 'Headsets are covered by IT.', expected_approval_level: 1 });
  } finally {
    await other.dispose();
  }

  const decisions: string[] = [];
  page.on('request', (r) => {
    if (r.method() === 'POST' && /\/(approve|reject)$/.test(r.url())) decisions.push(new URL(r.url()).pathname);
  });

  await approve.getByRole('button', { name: 'Approve' }).click();

  const notice = page.getByRole('alert').filter({ hasText: 'Your decision was not recorded' });
  await expect(notice).toContainText(/already rejected by Dev Manager/);
  await expect(notice).toContainText('Your comment was not saved:');
  await expect(notice).toContainText('Looks fine.');
  await expect(badge(page)).toHaveText('Rejected');
  await expect(page.getByRole('region', { name: 'Rejected' }).getByTestId('decision-note')).toHaveText('Headsets are covered by IT.');
  await expect(page.getByRole('form', { name: /Approve|Reject/ })).toHaveCount(0);

  // Exactly one decision call left the browser: the refused approve. No retry, no reject.
  expect(decisions).toEqual([`/api/requests/${id}/approve`]);
});

test('Only Managers reach the Manager screens', async ({ page }) => {
  await page.goto('/manager/requests');
  await logIn(page, accounts.procurement);
  await expect(page).toHaveURL(/\/procurement$/);
  await page.goto('/manager/requests');
  await expect(page).toHaveURL(/\/procurement$/);

  // The API, not the screen, is what refuses: Procurement cannot approve.
  const procurement = await ApiSession.login(accounts.procurement);
  try {
    await expect(procurement.call('POST', '/api/requests/1/approve', { comment: null })).rejects.toThrow(/→ 403/);
  } finally {
    await procurement.dispose();
  }

  await page.getByRole('button', { name: 'Log out' }).click();
  await expect(page).toHaveURL(/\/login$/);
  await logIn(page, accounts.manager);
  await expect(page).toHaveURL(/\/manager$/);
  await page.goto('/requests');
  await expect(page).toHaveURL(/\/manager$/);
});

test('Two Managers: only the assigned one decides; Procurement reassigns; the requester sees no names', async ({ page }) => {
  const title = unique('Projector');
  const id = await arrangePending(title, managerNames.manager);

  // 1. The other Manager does not have it in their inbox, but can read it, without decision forms.
  await page.goto('/manager/requests');
  await logIn(page, accounts.manager2);
  await expect(page.getByLabel('Manager', { exact: true })).toHaveValue('actionable');
  await expect(page.getByRole('list', { name: 'Requests' }).or(page.locator('.empty'))).toBeVisible();
  await expect(page.getByRole('link', { name: new RegExp(title) })).toHaveCount(0);
  await page.getByLabel('Manager', { exact: true }).selectOption({ label: 'Any Manager' });
  await page.getByRole('link', { name: new RegExp(title) }).click();
  await expect(page.getByText('Assigned to Dev Manager. Only they can approve or reject this request.')).toBeVisible();
  await expect(page.getByRole('form', { name: /Approve|Reject/ })).toHaveCount(0);

  // The API, not the screen, is what refuses.
  const other = await ApiSession.login(accounts.manager2);
  try {
    await expect(other.call('POST', `/api/requests/${id}/approve`, { comment: null, expected_approval_level: 1 })).rejects.toThrow(/→ 403.*NOT_ASSIGNED_MANAGER/);
  } finally {
    await other.dispose();
  }
  await page.getByRole('button', { name: 'Log out' }).click();
  await expect(page).toHaveURL(/\/login$/);

  // 2. The assigned Manager starts approving; meanwhile Procurement reassigns (Dev Manager is away).
  await page.goto(`/manager/requests/${id}`);
  await logIn(page, accounts.manager);
  const approve = page.getByRole('form', { name: 'Approve' });
  await approve.getByLabel('Comment (optional)').fill('Go ahead.');

  const procurement = await ApiSession.login(accounts.procurement);
  try {
    await procurement.call('POST', `/api/requests/${id}/assignment`, {
      level: 1,
      assigned_manager_id: await managerId(procurement, managerNames.manager2),
      expected_assigned_manager_id: await managerId(procurement, managerNames.manager),
      reason: 'Dev Manager on leave until Monday.',
    });
  } finally {
    await procurement.dispose();
  }

  await approve.getByRole('button', { name: 'Approve' }).click();
  const notice = page.getByRole('alert').filter({ hasText: 'Your decision was not recorded' });
  await expect(notice).toContainText('This request is now assigned to Dev Manager Two. Only they can approve or reject it.');
  await expect(notice).toContainText('Go ahead.');
  await expect(badge(page)).toHaveText('Pending approval');
  await expect(page.getByRole('form', { name: /Approve|Reject/ })).toHaveCount(0);
  await page.getByRole('button', { name: 'Log out' }).click();
  await expect(page).toHaveURL(/\/login$/);

  // 3. Procurement's history shows who changed it, from whom to whom, and why.
  await page.goto(`/procurement/requests/${id}`);
  await logIn(page, accounts.procurement);
  const history = page.getByRole('region', { name: 'History' });
  await expect(history).toContainText('Manager changed');
  await expect(history).toContainText('Dev Manager → Dev Manager Two');
  await expect(history).toContainText('Reason: Dev Manager on leave until Monday.');
  await expect(page.getByRole('region', { name: 'Responsible Manager' })).toContainText('Only Dev Manager Two can approve or reject');
  await page.getByRole('button', { name: 'Log out' }).click();
  await expect(page).toHaveURL(/\/login$/);

  // 4. The new Manager has it in their inbox and rejects it.
  await logIn(page, accounts.manager2);
  await expect(page).toHaveURL(/\/manager$/);
  await openRequests(page);
  await expect(page).toHaveURL(/\/manager\/requests$/);
  await page.getByRole('link', { name: new RegExp(title) }).click();
  const reject = page.getByRole('form', { name: 'Reject' });
  await reject.getByLabel('Reason for rejecting').fill('We already have a spare projector.');
  await reject.getByRole('button', { name: 'Reject' }).click();
  await expect(page.getByRole('region', { name: 'Rejected' })).toContainText('Decided by Dev Manager Two');
  await page.getByRole('button', { name: 'Log out' }).click();
  await expect(page).toHaveURL(/\/login$/);

  // 5. The Employee sees a generic event with a role only: no Manager names, no internal reason.
  await page.goto(`/requests/${id}`);
  await logIn(page, accounts.employee);
  await expect(page.locator('.badge')).toHaveText('Rejected');
  const employeeHistory = page.getByRole('region', { name: 'History' });
  await expect(employeeHistory).toContainText('Approver changed');
  await expect(page.getByText('Dev Manager')).toHaveCount(0);
  await expect(page.getByText('on leave')).toHaveCount(0);
});
