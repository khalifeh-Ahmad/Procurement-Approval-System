import { expect, test, type Page } from '@playwright/test';
import { ApiSession, PASSWORD, accounts } from './support/api';

const unique = (label: string) => `${label} ${Date.now().toString(36)}`;

async function logIn(page: Page) {
  await page.getByLabel('Email').fill(accounts.employee);
  await page.getByLabel('Password').fill(PASSWORD);
  await page.getByRole('button', { name: 'Log in' }).click();
}

test('Employee logs in, drafts, fixes submit errors, submits and logs out', async ({ page }) => {
  const title = unique('Laptops for new hires');

  // No session: any Employee page leads to login and back.
  await page.goto('/requests');
  await expect(page).toHaveURL(/\/login\?next=%2Frequests$/);
  await logIn(page);
  await expect(page.getByRole('heading', { name: 'My requests' })).toBeVisible();

  // Session restoration: a full reload asks /api/me and stays logged in.
  await page.reload();
  await expect(page.getByRole('heading', { name: 'My requests' })).toBeVisible();

  // Create an incomplete draft: a draft may be saved without everything.
  await page.getByRole('link', { name: 'New request' }).click();
  await page.getByLabel('Title').fill(title);
  await page.getByLabel('Item 1 description').fill('Laptop');
  await page.getByRole('button', { name: 'Save draft' }).click();
  await expect(page).toHaveURL(/\/requests\/\d+\/edit\?saved=1$/);
  await expect(page.getByText('Draft saved.')).toBeVisible();
  const id = page.url().match(/\/requests\/(\d+)\/edit/)![1];

  // Submitting reports every problem from the API at once (422 SUBMISSION_INCOMPLETE).
  await page.getByRole('button', { name: 'Save and submit' }).click();
  const problems = page.getByRole('alert').filter({ hasText: 'Please fix the following' });
  await expect(problems).toContainText('The request is incomplete and cannot be submitted.');
  await expect(page.getByText('Your changes were saved as a draft, but the request was not submitted.')).toBeVisible();
  await expect(page.getByLabel('Justification')).toHaveAccessibleDescription('A justification is required.');
  await expect(page.getByLabel('Currency')).toHaveAccessibleDescription('A currency is required.');
  await expect(page.getByLabel('Quantity')).toHaveAccessibleDescription('Item 1 needs a quantity of at least 1.');

  // Fix them, add a second item, and submit.
  await page.getByLabel('Justification').fill('Two developers start on 3 November.');
  await page.getByLabel('Currency').selectOption('EUR');
  await page.getByLabel('Quantity').fill('2');
  await page.getByRole('button', { name: 'Add item' }).click();
  await page.getByLabel('Item 2 description').fill('Docking station');
  await page.getByRole('group', { name: 'Item 2' }).getByLabel('Quantity').fill('2');
  await page.getByRole('button', { name: 'Save and submit' }).click();

  // Detail: status, items and the Employee-visible history.
  await expect(page).toHaveURL(new RegExp(`/requests/${id}$`));
  await expect(page.locator('.badge')).toHaveText('Submitted');
  await expect(page.getByRole('cell', { name: 'Docking station' })).toBeVisible();
  const history = page.getByRole('region', { name: 'History' }).getByRole('listitem');
  await expect(history).toHaveCount(2);
  await expect(history.nth(0)).toContainText('Draft created');
  await expect(history.nth(1)).toContainText('Submitted');
  await expect(history.nth(1)).toContainText('by Employee');
  await expect(page.getByRole('link', { name: 'Edit draft' })).toHaveCount(0);

  // A submitted request cannot be edited any more.
  await page.goto(`/requests/${id}/edit`);
  await expect(page.getByText('This request can no longer be edited')).toBeVisible();

  // The list shows it, and filtering by status works.
  await page.goto('/requests?status=SUBMITTED');
  await expect(page.getByRole('link', { name: new RegExp(title) })).toBeVisible();
  await page.getByLabel('Status').selectOption('DRAFT');
  await expect(page.getByRole('link', { name: new RegExp(title) })).toHaveCount(0);

  // Logout ends the server session: protected pages lead back to login.
  await page.getByRole('button', { name: 'Log out' }).click();
  await expect(page).toHaveURL(/\/login$/);
  await expect(page.getByText('You have been logged out.')).toBeVisible();
  await page.goto(`/requests/${id}`);
  await expect(page).toHaveURL(/\/login\?next=/);
});

test('Employee sees the Manager’s rejection reason as plain text in the decision and history', async ({ page }) => {
  const reason = 'Over budget this quarter.\n<b>Ask again in Q1</b>';

  // Arrange through the API: Employee submits; Procurement adds a quotation and forwards it to
  // the Manager; the Manager rejects. Each step must succeed (ApiSession throws otherwise).
  const employee = await ApiSession.login(accounts.employee);
  const procurement = await ApiSession.login(accounts.procurement);
  const manager = await ApiSession.login(accounts.manager);
  try {
    const created = await employee.call('POST', '/api/requests', {
      title: unique('Standing desks'),
      justification: 'Ergonomics',
      currency: 'EUR',
      items: [{ description: 'Standing desk', quantity: 3 }],
    });
    const id = created.data.id;
    await employee.call('POST', `/api/requests/${id}/submit`);

    const supplier = await procurement.call('POST', '/api/suppliers', { name: unique('Desk supplier') });
    const quoted = await procurement.call('POST', `/api/requests/${id}/quotations`, {
      supplier_id: supplier.data.id,
      total_amount: '1500.00',
      currency: 'EUR',
    });
    await procurement.call('POST', `/api/requests/${id}/forward`, {
      selected_quotation_id: quoted.data.quotations[0].id,
      recommendation_reason: 'Only offer',
      expected_quotation_revision: quoted.data.quotation_revision,
    });
    const forwarded = await employee.call('GET', `/api/requests/${id}`);
    expect(forwarded.data.status).toBe('PENDING_APPROVAL');
    await manager.call('POST', `/api/requests/${id}/reject`, { reason });

    await page.goto(`/requests/${id}`);
    await logIn(page);

    await expect(page.locator('.badge')).toHaveText('Rejected');
    const decision = page.getByRole('region', { name: 'Rejected' });
    await expect(decision.getByTestId('decision-note')).toHaveText(reason, { useInnerText: true });
    await expect(page.locator('b')).toHaveCount(0); // not rendered as HTML

    const history = page.getByRole('region', { name: 'History' }).getByRole('listitem');
    await expect(history).toHaveCount(4);
    await expect(history.nth(2)).toContainText('Forwarded for approval');
    await expect(history.nth(2)).toContainText('by Procurement');
    await expect(history.nth(3)).toContainText('Rejected');
    await expect(history.nth(3)).toContainText('by Manager');
    await expect(history.nth(3)).toContainText('Ask again in Q1');

    // Staff-only data never reaches the Employee screen.
    await expect(page.getByText('Only offer')).toHaveCount(0);
    await expect(page.getByText('1500.00')).toHaveCount(0);
  } finally {
    await Promise.all([employee.dispose(), procurement.dispose(), manager.dispose()]);
  }
});
