import { expect, test, type Page } from '@playwright/test';
import {
  accounts,
  addQuotation,
  approveLevel1,
  arrangeQuoted,
  as,
  clearInbox,
  forwardToTwo,
  managerId,
  managerNames,
} from './support/api';
import { logIn, openRequests, unique } from './support/ui';

// Requests at or above the demo threshold (10000.00): two different Managers approve, in order.

const badge = (page: Page) => page.locator('.badge').first();
const approveForm = (page: Page) => page.getByRole('form', { name: 'Approve' });
const rejectForm = (page: Page) => page.getByRole('form', { name: 'Reject' });
const decisionForms = (page: Page) => page.getByRole('form', { name: /Approve|Reject/ });
const forwardForm = (page: Page) => page.getByRole('form', { name: 'Forward to the Manager' });
const refusedNotice = (page: Page) => page.getByRole('alert').filter({ hasText: 'Your decision was not recorded' });
const row = (page: Page, title: string) => page.getByRole('link', { name: new RegExp(title) });

async function logOut(page: Page) {
  await page.getByRole('button', { name: 'Log out' }).click();
  await expect(page).toHaveURL(/\/login$/);
}

/** Opens a page as this user; the page is left logged out by the previous step. */
async function openAs(page: Page, email: string, path: string) {
  await page.goto(path);
  await logIn(page, email);
  await expect(page.getByRole('button', { name: 'Log out' })).toBeVisible();
}

/** Bodies of the POSTs the browser sends to a request's `action` from now on, oldest first. */
function recordPosts(page: Page, action: RegExp): { path: string; body: Record<string, unknown> }[] {
  const posts: { path: string; body: Record<string, unknown> }[] = [];
  page.on('request', (r) => {
    const { pathname } = new URL(r.url());
    if (r.method() === 'POST' && action.test(pathname)) posts.push({ path: pathname, body: r.postDataJSON() });
  });
  return posts;
}

/** Opens the request as the Employee; neither the page nor the response behind it names anything staff-only. */
async function employeeSees(page: Page, id: number, supplier: string) {
  const response = page.waitForResponse((r) => new URL(r.url()).pathname === `/api/requests/${id}` && r.request().method() === 'GET');
  await openAs(page, accounts.employee, `/requests/${id}`);
  const body = await (await response).text();
  await expect(page.getByRole('region', { name: 'History' })).toBeVisible();
  const text = await page.locator('main').innerText();

  for (const secret of [supplier, '18400', '18,400', '10000', '10,000', 'Best warranty', 'Dev Manager', 'Dev Procurement']) {
    expect(body, 'response').not.toContain(secret);
    expect(text, 'page').not.toContain(secret);
  }
  // LEVEL_1_APPROVED (the event name) is upper case; nothing else may mention levels.
  expect(body).not.toMatch(/level|threshold|policy|second_manager/);
  expect(text).not.toMatch(/level|threshold|policy|of 2|of two|second|final approval/i);
}

test('Two approvals: Procurement chooses both Managers, each approves in turn, the Employee sees no internals', async ({ page }) => {
  const title = unique('Projectors');
  const supplier = unique('Beamer Co');
  const id = await arrangeQuoted(title, ['18400.50'], supplier);
  await clearInbox(accounts.manager2);

  // 1. Procurement: the amount needs two Managers, and each select leaves out the other's choice.
  await openAs(page, accounts.procurement, `/procurement/requests/${id}`);
  const forward = forwardForm(page);
  await expect(forward.getByLabel('Manager who decides')).toBeVisible();
  await forward.getByLabel(new RegExp(supplier)).check();
  await expect(forward).toContainText('Needs two approvals: 10000.00 EUR or more (demo policy).');
  const first = forward.getByLabel('First Manager');
  const second = forward.getByLabel('Second Manager (final approval)');
  await first.selectOption({ label: managerNames.manager });
  await expect(second.getByRole('option', { name: managerNames.manager, exact: true })).toHaveCount(0);
  await second.selectOption({ label: managerNames.manager2 });
  await expect(first.getByRole('option', { name: managerNames.manager2, exact: true })).toHaveCount(0);
  await forward.getByLabel('Recommendation reason').fill('Best warranty.');
  await forward.getByRole('button', { name: 'Forward to Manager' }).click();

  await expect(badge(page)).toHaveText('Pending approval');
  const managers = page.getByRole('region', { name: 'Responsible Managers' });
  await expect(managers.getByRole('group', { name: 'Level 1' })).toContainText('Waiting for Dev Manager');
  await expect(managers.getByRole('group', { name: 'Level 2' })).toContainText('Next: Dev Manager Two');
  await logOut(page);

  // 2. The second Manager's turn has not come: not in the inbox, no forms.
  await openAs(page, accounts.manager2, `/manager/requests/${id}`);
  await expect(page.getByText('Approval 1 of 2 is assigned to Dev Manager. Only they can approve or reject this request now.')).toBeVisible();
  await expect(decisionForms(page)).toHaveCount(0);
  await logOut(page);

  // 3. The first Manager finds it under "Awaiting my decision" and approves with a comment.
  await logIn(page, accounts.manager);
  await openRequests(page);
  await expect(page.getByLabel('Manager', { exact: true })).toHaveValue('actionable');
  await expect(page.getByLabel('Status')).toHaveValue('PENDING_APPROVAL');
  await expect(row(page, title)).toContainText('Dev Manager, approval 1 of 2');
  await row(page, title).click();
  await expect(page.getByRole('region', { name: 'Your decision' })).toContainText('Approving passes the request to Dev Manager Two for the final approval; rejecting is final.');
  for (const field of [approveForm(page).getByLabel('Comment (optional)'), rejectForm(page).getByLabel('Reason for rejecting')]) {
    await expect(field).toHaveAccessibleDescription(/Visible to the requester\. Do not include supplier names, amounts, budget figures or the recommendation\./);
  }
  await approveForm(page).getByLabel('Comment (optional)').fill('Needed for the new meeting rooms.');
  await approveForm(page).getByRole('button', { name: 'Approve (first of two)' }).click();

  const recorded = page.getByRole('status').filter({ hasText: 'Your approval was recorded' });
  await expect(recorded).toContainText('The request now awaits Dev Manager Two');
  await expect(recorded).toBeFocused();
  await expect(badge(page)).toHaveText('Pending approval');
  await expect(decisionForms(page)).toHaveCount(0);
  await expect(page.getByRole('region', { name: 'History' })).toContainText('First approval');

  // 4. It has left their inbox, and is still among all the requests assigned to them.
  await openRequests(page);
  await expect(page.getByLabel('Manager', { exact: true })).toHaveValue('actionable');
  await expect(page.getByRole('list', { name: 'Requests' }).or(page.locator('.empty'))).toBeVisible();
  await expect(row(page, title)).toHaveCount(0);
  await page.getByLabel('Status').selectOption({ label: 'All' });
  await expect(page.getByLabel('Manager', { exact: true })).toHaveValue('approver');
  await expect(row(page, title)).toContainText('Dev Manager Two, approval 2 of 2');
  await logOut(page);

  // 5. The Employee sees the first approval and its comment, and no decision yet.
  await employeeSees(page, id, supplier);
  await expect(badge(page)).toHaveText('Pending approval');
  const entry = page.getByRole('region', { name: 'History' }).getByRole('listitem').last();
  await expect(entry).toContainText('First approval');
  await expect(entry).toContainText('by Manager');
  await expect(entry).toContainText('Needed for the new meeting rooms.');
  await expect(page.getByTestId('decision-note')).toHaveCount(0);
  await logOut(page);

  // 6. The second Manager finds it on the Overview and in the inbox, and gives the final approval.
  await logIn(page, accounts.manager2);
  await expect(page).toHaveURL(/\/manager$/);
  const card = page.getByRole('region', { name: 'Needs your action' }).getByRole('listitem').filter({ hasText: title });
  await expect(card).toContainText('First approved');
  await openRequests(page);
  await expect(row(page, title)).toContainText('Dev Manager Two, approval 2 of 2');
  await row(page, title).click();
  await expect(page.getByRole('region', { name: 'Procurement recommendation' })).toContainText('Approved by Dev Manager');
  await approveForm(page).getByLabel('Comment (optional)').fill('Approved, order them.');
  await approveForm(page).getByRole('button', { name: 'Approve (final approval)' }).click();
  await expect(badge(page)).toHaveText('Approved');
  await expect(page.getByRole('region', { name: 'Approved' })).toContainText('by Dev Manager Two');

  // Out of the inbox, and still found as theirs; "Assigned to me" alone is level 1 only.
  await openRequests(page);
  const managerFilter = page.getByLabel('Manager', { exact: true });
  await expect(managerFilter).toHaveValue('actionable');
  await page.getByLabel('Status').selectOption({ label: 'Approved' });
  await expect(managerFilter.locator('option:checked')).toHaveText('Assigned to me (any level)');
  await expect(row(page, title)).toContainText('Dev Manager Two (decided)');
  await managerFilter.selectOption({ label: 'Assigned to me' });
  await expect(page.getByText('listed under “Assigned to me (any level)”')).toBeVisible();
  await expect(page.getByRole('list', { name: 'Requests' }).or(page.locator('.empty'))).toBeVisible();
  await expect(row(page, title)).toHaveCount(0);
  await logOut(page);

  // 7. The Employee sees the outcome.
  await employeeSees(page, id, supplier);
  await expect(badge(page)).toHaveText('Approved');
  await expect(page.getByTestId('decision-note')).toHaveText('Approved, order them.');
  await expect(page.getByRole('region', { name: 'History' })).toContainText('Needed for the new meeting rooms.');
});

test('Exactly 10000.00 needs two Managers, 9999.99 one; switching quotation drops the second choice', async ({ page }) => {
  const supplier = unique('Edge Ltd');
  const amounts = ['10000.00', '9999.99'];
  const one = await arrangeQuoted(unique('Below'), amounts, supplier);
  const two = await arrangeQuoted(unique('Exactly'), amounts, unique('Rim Ltd'));
  const posts = recordPosts(page, /\/forward$/);

  // 9999.99, after first choosing 10000.00 and a second Manager.
  await openAs(page, accounts.procurement, `/procurement/requests/${one}`);
  const forward = forwardForm(page);
  const second = forward.getByLabel('Second Manager (final approval)');
  await forward.getByLabel(/— 10000\.00 EUR/).check();
  await forward.getByLabel('First Manager').selectOption({ label: managerNames.manager });
  await second.selectOption({ label: managerNames.manager2 });
  await forward.getByLabel(/— 9999\.99 EUR/).check();
  await expect(second).toHaveCount(0);
  await expect(forward).not.toContainText('Needs two approvals');
  await expect(forward.getByLabel('Manager who decides').locator('option:checked')).toHaveText(managerNames.manager);
  await forward.getByLabel('Recommendation reason').fill('Just enough.');
  await forward.getByRole('button', { name: 'Forward to Manager' }).click();
  await expect(page.getByRole('region', { name: 'Forwarded to the Manager' })).toContainText(/Manager who decides\s*Dev Manager/);
  expect(posts.map((post) => post.body.second_manager_id)).toEqual([null]);

  // 10000.00: without a second Manager the API refuses, next to the field; with one, it is stored.
  await page.goto(`/procurement/requests/${two}`);
  await forward.getByLabel(/— 10000\.00 EUR/).check();
  await forward.getByLabel('First Manager').selectOption({ label: managerNames.manager });
  await forward.getByLabel('Recommendation reason').fill('Just over.');
  await forward.getByRole('button', { name: 'Forward to Manager' }).click();
  await expect(second).toHaveAccessibleDescription('A second Manager is required: the amount is at or above EUR 10000.00.');
  await expect(badge(page)).toHaveText('Submitted');
  await second.selectOption({ label: managerNames.manager2 });
  await forward.getByRole('button', { name: 'Forward to Manager' }).click();
  await expect(page.getByRole('region', { name: 'Forwarded to the Manager' })).toContainText('Two, for 10000.00 EUR or more (demo policy)');
});

test('The first Manager rejects: final, the second Manager gets no turn', async ({ page }) => {
  const supplier = unique('Screen Co');
  const id = await arrangeQuoted(unique('Wall screen'), ['18400.50'], supplier);
  await forwardToTwo(id);

  await openAs(page, accounts.manager, `/manager/requests/${id}`);
  await rejectForm(page).getByLabel('Reason for rejecting').fill('Not this year.');
  await rejectForm(page).getByRole('button', { name: 'Reject' }).click();
  await expect(badge(page)).toHaveText('Rejected');
  await expect(page.getByRole('region', { name: 'Rejected' })).toContainText('by Dev Manager');
  await expect(page.getByRole('region', { name: 'Procurement recommendation' })).toContainText('Not reached');
  await logOut(page);

  await openAs(page, accounts.manager2, `/manager/requests/${id}`);
  await expect(badge(page)).toHaveText('Rejected');
  await expect(decisionForms(page)).toHaveCount(0);
  await logOut(page);

  await employeeSees(page, id, supplier);
  await expect(page.getByTestId('decision-note')).toHaveText('Not this year.');
  await expect(page.getByRole('region', { name: 'History' })).not.toContainText('First approval');
});

test('The second Manager rejects: final, the first approval stays in the history', async ({ page }) => {
  const supplier = unique('Screen Co');
  const id = await arrangeQuoted(unique('Video wall'), ['18400.50'], supplier);
  await forwardToTwo(id);
  await approveLevel1(id, 'Fine for our team.');

  await openAs(page, accounts.manager2, `/manager/requests/${id}`);
  await rejectForm(page).getByLabel('Reason for rejecting').fill('Over the yearly budget.');
  await rejectForm(page).getByRole('button', { name: 'Reject' }).click();
  await expect(badge(page)).toHaveText('Rejected');
  await expect(page.getByRole('region', { name: 'Rejected' })).toContainText('by Dev Manager Two');
  await expect(page.getByRole('region', { name: 'History' })).toContainText('First approval');
  await logOut(page);

  await employeeSees(page, id, supplier);
  await expect(page.getByTestId('decision-note')).toHaveText('Over the yearly budget.');
  await expect(page.getByRole('region', { name: 'History' })).toContainText('Fine for our team.');
});

test('Procurement reassigns level 2 after the first approval; level 1 stays as it was', async ({ page }) => {
  const supplier = unique('Audio Co');
  const title = unique('Loudspeakers');
  const id = await arrangeQuoted(title, ['18400.50'], supplier);
  await forwardToTwo(id);
  await approveLevel1(id);

  await openAs(page, accounts.procurement, `/procurement/requests/${id}`);
  const managers = page.getByRole('region', { name: 'Responsible Managers' });
  const level1 = managers.getByRole('group', { name: 'Level 1' });
  const level2 = managers.getByRole('group', { name: 'Level 2' });
  await expect(level1).toContainText('Approved by Dev Manager');
  await expect(level1.getByRole('button')).toHaveCount(0);
  await expect(level2).toContainText('Waiting for Dev Manager Two');

  await level2.getByRole('button', { name: 'Change level 2 Manager' }).click();
  const choice = level2.getByLabel('New Manager');
  await expect(choice.getByRole('option', { name: managerNames.manager3 })).toHaveCount(1);
  for (const name of [managerNames.manager, managerNames.manager2]) {
    await expect(choice.getByRole('option', { name, exact: true })).toHaveCount(0);
  }
  await choice.selectOption({ label: managerNames.manager3 });
  await level2.getByLabel('Reason').fill('Dev Manager Two is on leave.');
  await level2.getByRole('button', { name: 'Change level 2 Manager' }).click();
  await expect(level2).toContainText('Waiting for Dev Manager Three');
  await expect(level1).toContainText('Approved by Dev Manager');
  await expect(page.getByRole('region', { name: 'History' })).toContainText('Dev Manager Two → Dev Manager Three');
  await logOut(page);

  await openAs(page, accounts.manager3, `/manager/requests/${id}`);
  await approveForm(page).getByRole('button', { name: 'Approve (final approval)' }).click();
  await expect(page.getByRole('region', { name: 'Approved' })).toContainText('by Dev Manager Three');
  await page.goto('/manager/requests?status=APPROVED&assigned=approver');
  await expect(row(page, title)).toContainText('Dev Manager Three (decided)');
  await logOut(page);

  // It followed the reassignment: no longer among Dev Manager Two's.
  await openAs(page, accounts.manager2, '/manager/requests?status=ALL&assigned=approver');
  await expect(page.getByLabel('Status')).toHaveValue('');
  await expect(page.getByLabel('Manager', { exact: true })).toHaveValue('approver');
  await expect(page.getByRole('list', { name: 'Requests' }).or(page.locator('.empty'))).toBeVisible();
  await expect(row(page, title)).toHaveCount(0);
  await logOut(page);

  await employeeSees(page, id, supplier);
  await expect(page.getByRole('region', { name: 'History' })).toContainText('Approver changed');
  await expect(page.getByText('on leave')).toHaveCount(0);
});

test('Stale level-1 screen: approved in another session; one call, nothing resent', async ({ page }) => {
  const id = await arrangeQuoted(unique('Cameras'), ['18400.50'], unique('Lens Co'));
  await forwardToTwo(id);

  await openAs(page, accounts.manager, `/manager/requests/${id}`);
  await rejectForm(page).getByLabel('Reason for rejecting').fill('Changed my mind.');
  await approveLevel1(id);
  const posts = recordPosts(page, /\/(approve|reject)$/);
  await rejectForm(page).getByRole('button', { name: 'Reject' }).click();

  const notice = refusedNotice(page);
  await expect(notice).toContainText('Level 1 was already approved by Dev Manager. The request now awaits Dev Manager Two.');
  await expect(notice).toContainText('Your reason was not saved:');
  await expect(notice).toContainText('Changed my mind.');
  await expect(badge(page)).toHaveText('Pending approval');
  await expect(decisionForms(page)).toHaveCount(0);
  await page.waitForLoadState('networkidle');
  expect(posts).toEqual([{ path: `/api/requests/${id}/reject`, body: { reason: 'Changed my mind.', expected_approval_level: 1 } }]);
});

test('Level 2 reassigned while its Manager is deciding: one call, the text is kept', async ({ page }) => {
  const id = await arrangeQuoted(unique('Microphones'), ['18400.50'], unique('Sound Co'));
  await forwardToTwo(id);
  await approveLevel1(id);

  await openAs(page, accounts.manager2, `/manager/requests/${id}`);
  await approveForm(page).getByLabel('Comment (optional)').fill('Good choice.');
  await as(accounts.procurement, async (procurement) =>
    procurement.call('POST', `/api/requests/${id}/assignment`, {
      level: 2,
      assigned_manager_id: await managerId(procurement, managerNames.manager3),
      expected_assigned_manager_id: await managerId(procurement, managerNames.manager2),
      reason: 'On leave.',
    }),
  );
  const posts = recordPosts(page, /\/(approve|reject)$/);
  await approveForm(page).getByRole('button', { name: 'Approve (final approval)' }).click();

  const notice = refusedNotice(page);
  await expect(notice).toContainText('This request is now assigned to Dev Manager Three. Only they can approve or reject it.');
  await expect(notice).toContainText('Good choice.');
  await expect(badge(page)).toHaveText('Pending approval');
  await expect(decisionForms(page)).toHaveCount(0);
  await page.waitForLoadState('networkidle');
  expect(posts).toEqual([{ path: `/api/requests/${id}/approve`, body: { comment: 'Good choice.', expected_approval_level: 2 } }]);
});

test('Stale two-level forward: refused, one call, and the user must choose again', async ({ page }) => {
  const supplier = unique('Tripod Co');
  const id = await arrangeQuoted(unique('Tripods'), ['18400.50'], supplier);

  await openAs(page, accounts.procurement, `/procurement/requests/${id}`);
  const forward = forwardForm(page);
  const quotation = forward.getByLabel(/— 18400\.50 EUR/);
  await quotation.check();
  await forward.getByLabel('First Manager').selectOption({ label: managerNames.manager });
  await forward.getByLabel('Second Manager (final approval)').selectOption({ label: managerNames.manager2 });
  await forward.getByLabel('Recommendation reason').fill('Only offer.');
  await as(accounts.procurement, (colleague) => addQuotation(colleague, id, unique('Cheap Co'), '9000.00'));
  const posts = recordPosts(page, /\/forward$/);
  await forward.getByRole('button', { name: 'Forward to Manager' }).click();

  await expect(page.getByRole('alert').filter({ hasText: 'This request has changed' })).toContainText('Quotations changed; review and retry.');
  await expect(forward.getByLabel(/— 9000\.00 EUR/)).toBeVisible();
  await expect(quotation).not.toBeChecked();
  await expect(badge(page)).toHaveText('Submitted');
  await page.waitForLoadState('networkidle');
  expect(posts).toHaveLength(1);
});
