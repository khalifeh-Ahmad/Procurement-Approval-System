import { expect, test, type Page } from '@playwright/test';
import { ApiSession, accounts } from './support/api';
import { logIn, openRequests, unique } from './support/ui';

const quotationsTable = (page: Page) => page.getByRole('region', { name: 'Quotations' });
const revision = (page: Page) => page.getByTestId('quotation-revision');

async function addQuotation(page: Page, supplier: string, amount: string) {
  await page.getByRole('button', { name: 'Add quotation' }).click();
  const form = page.getByRole('form', { name: 'Add a quotation' });
  await form.getByLabel('Find supplier').fill(supplier);
  await expect(form.getByRole('option', { name: supplier })).toHaveCount(1);
  await form.getByLabel('Supplier', { exact: true }).selectOption({ label: supplier });
  await form.getByLabel('Total amount').fill(amount);
  await form.getByRole('button', { name: 'Add quotation' }).click();
  await expect(form).toHaveCount(0);
}

test('Employee submits, Procurement adds quotations and forwards, the request is pending approval', async ({ page }) => {
  const title = unique('Monitors for the design team');
  const supplierA = unique('Screens Ltd');
  const supplierB = unique('Display House');

  // 1. Employee creates and submits a request in the browser.
  await page.goto('/requests/new');
  await logIn(page, accounts.employee);
  await page.getByLabel('Title').fill(title);
  await page.getByLabel('Justification').fill('Two designers need a second screen.');
  await page.getByLabel('Currency').selectOption('EUR');
  await page.getByLabel('Item 1 description').fill('27" monitor');
  await page.getByLabel('Quantity').fill('2');
  await page.getByRole('button', { name: 'Save draft' }).click();
  await expect(page.getByText('Draft saved.')).toBeVisible();
  await page.getByRole('button', { name: 'Save and submit' }).click();
  await expect(page.locator('.badge')).toHaveText('Submitted');
  const id = page.url().match(/\/requests\/(\d+)$/)![1];
  await page.getByRole('button', { name: 'Log out' }).click();
  await expect(page).toHaveURL(/\/login$/);

  // 2. Procurement logs in, lands on its Overview (not the Employee screens) and opens its request list.
  await logIn(page, accounts.procurement);
  await expect(page).toHaveURL(/\/procurement$/);
  await openRequests(page);
  await expect(page).toHaveURL(/\/procurement\/requests$/);
  await expect(page.getByRole('heading', { name: 'Requests', exact: true })).toBeVisible();

  // 3. Suppliers: add two, find one by searching, and edit it.
  await page.getByRole('navigation', { name: 'Main' }).getByRole('link', { name: 'Suppliers' }).click();
  const addSupplier = page.getByRole('form', { name: 'Add a supplier' });
  for (const name of [supplierA, supplierB]) {
    await addSupplier.getByLabel('Name').fill(name);
    await addSupplier.getByRole('button', { name: 'Add supplier' }).click();
    await expect(page.getByRole('status')).toHaveText(`Supplier “${name}” added.`);
  }
  await page.getByRole('searchbox', { name: 'Search' }).fill(supplierB);
  await page.getByRole('button', { name: 'Search', exact: true }).click();
  await expect(page).toHaveURL(/\?search=/);
  const suppliers = page.getByRole('list', { name: 'Suppliers' }).getByRole('listitem');
  await expect(suppliers).toHaveCount(1);
  await page.getByRole('button', { name: `Edit ${supplierB}` }).click();
  await page.getByRole('form', { name: `Edit ${supplierB}` }).getByLabel('Contact details').fill('orders@display.test');
  await page.getByRole('button', { name: 'Save supplier' }).click();
  await expect(suppliers.first()).toContainText('orders@display.test');

  // 4. Open the submitted request: staff details, and no forwarding before a quotation exists.
  await page.goto('/procurement/requests?status=SUBMITTED');
  await page.getByRole('link', { name: new RegExp(title) }).click();
  await expect(page).toHaveURL(new RegExp(`/procurement/requests/${id}$`));
  await expect(page.getByRole('region', { name: 'Details' })).toContainText('Dev Employee');
  await expect(revision(page)).toHaveText('Quotation revision 0');
  await expect(page.getByRole('form', { name: 'Forward to the Manager' })).toHaveCount(0);

  // 5. Quotations: add two (money typed as decimals), fix one, and watch the revision count up.
  await addQuotation(page, supplierA, '3100');
  await expect(revision(page)).toHaveText('Quotation revision 1');
  await addQuotation(page, supplierB, '2950.5');
  await expect(revision(page)).toHaveText('Quotation revision 2');
  await expect(quotationsTable(page).getByRole('cell', { name: '2950.50 EUR' })).toBeVisible();

  // A bad amount is the API's 422, shown next to the field; nothing changes.
  await page.getByRole('button', { name: `Edit the quotation from ${supplierA}` }).click();
  const edit = page.getByRole('form', { name: `Edit the quotation from ${supplierA}` });
  await edit.getByLabel('Total amount').fill('12.345');
  await edit.getByRole('button', { name: 'Save quotation' }).click();
  await expect(edit.getByLabel('Total amount')).toHaveAccessibleDescription(/at most 2 decimal places/);
  await expect(revision(page)).toHaveText('Quotation revision 2');
  await edit.getByLabel('Total amount').fill('3000.00');
  await edit.getByRole('button', { name: 'Save quotation' }).click();
  await expect(quotationsTable(page).getByRole('cell', { name: '3000.00 EUR' })).toBeVisible();
  await expect(revision(page)).toHaveText('Quotation revision 3');

  // 6. Forward: select a quotation, give the reason.
  const forward = page.getByRole('form', { name: 'Forward to the Manager' });
  await expect(forward).toContainText('You are forwarding quotation revision 3');
  await forward.getByLabel(new RegExp(supplierB)).check();
  await forward.getByLabel('Recommendation reason').fill('Lowest price, delivery in 5 days.');
  await forward.getByLabel('Manager who decides').selectOption({ label: 'Dev Manager' });
  await forward.getByRole('button', { name: 'Forward to Manager' }).click();

  // 7. Pending approval, with the forwarding shown read-only.
  await expect(page.locator('.badge').first()).toHaveText('Pending approval');
  const forwarded = page.getByRole('region', { name: 'Forwarded to the Manager' });
  await expect(forwarded).toContainText(`${supplierB} — 2950.50 EUR`);
  await expect(forwarded).toContainText('Lowest price, delivery in 5 days.');
  await expect(forwarded).toContainText('Dev Procurement');
  await expect(forwarded).toContainText(/Manager who decides\s*Dev Manager/);
  await expect(page.getByRole('form', { name: 'Forward to the Manager' })).toHaveCount(0);
  await expect(page.getByRole('button', { name: /Add quotation|Edit the quotation|Delete the quotation/ })).toHaveCount(0);
  await page.reload();
  await expect(page.getByRole('region', { name: 'Forwarded to the Manager' })).toContainText(supplierB);

  // 8. The Employee sees the new status and the event, but no Procurement data.
  await page.getByRole('button', { name: 'Log out' }).click();
  await expect(page).toHaveURL(/\/login$/);
  await page.goto(`/requests/${id}`);
  await logIn(page, accounts.employee);
  await expect(page.locator('.badge')).toHaveText('Pending approval');
  await expect(page.getByRole('region', { name: 'History' })).toContainText('Forwarded for approval');
  await expect(page.getByText(supplierB)).toHaveCount(0);
  await expect(page.getByText('2950.50')).toHaveCount(0);
  await expect(page.getByText('Lowest price')).toHaveCount(0);
});

test('Forwarding after someone else changed the quotations shows the conflict and the latest quotations', async ({ page }) => {
  // Arrange through the API: a submitted request with one quotation (revision 1).
  const employee = await ApiSession.login(accounts.employee);
  const colleague = await ApiSession.login(accounts.procurement);
  try {
    const created = await employee.call('POST', '/api/requests', {
      title: unique('Chairs'),
      justification: 'Old chairs are broken.',
      currency: 'EUR',
      items: [{ description: 'Office chair', quantity: 4 }],
    });
    const id = created.data.id;
    await employee.call('POST', `/api/requests/${id}/submit`);
    const first = await colleague.call('POST', '/api/suppliers', { name: unique('Chair Co') });
    const second = await colleague.call('POST', '/api/suppliers', { name: unique('Seat Shop') });
    await colleague.call('POST', `/api/requests/${id}/quotations`, { supplier_id: first.data.id, total_amount: '800.00', currency: 'EUR' });

    await page.goto(`/procurement/requests/${id}`);
    await logIn(page, accounts.procurement);
    await expect(revision(page)).toHaveText('Quotation revision 1');
    const forward = page.getByRole('form', { name: 'Forward to the Manager' });
    await forward.getByLabel(new RegExp(first.data.name)).check();
    await forward.getByLabel('Recommendation reason').fill('Only offer so far.');
    await forward.getByLabel('Manager who decides').selectOption({ label: 'Dev Manager' });

    // Meanwhile a colleague records a cheaper quotation (revision 2).
    await colleague.call('POST', `/api/requests/${id}/quotations`, { supplier_id: second.data.id, total_amount: '650.00', currency: 'EUR' });

    await forward.getByRole('button', { name: 'Forward to Manager' }).click();
    const conflict = page.getByRole('alert').filter({ hasText: 'This request has changed' });
    await expect(conflict).toContainText('Quotations changed; review and retry.');
    await expect(revision(page)).toHaveText('Quotation revision 2');
    await expect(quotationsTable(page).getByRole('cell', { name: '650.00 EUR' })).toBeVisible();
    await expect(page.locator('.badge').first()).toHaveText('Submitted'); // nothing was forwarded
    await expect(forward.getByLabel(new RegExp(first.data.name))).not.toBeChecked();
    await expect(forward.getByLabel('Recommendation reason')).toHaveValue('Only offer so far.');
    await expect(forward.getByLabel('Manager who decides')).toHaveValue(/\d+/); // kept: not part of the conflict

    // The user reviews and forwards again, deliberately, with the new quotation.
    await forward.getByLabel(new RegExp(second.data.name)).check();
    await forward.getByRole('button', { name: 'Forward to Manager' }).click();
    await expect(page.locator('.badge').first()).toHaveText('Pending approval');
    await expect(page.getByRole('region', { name: 'Forwarded to the Manager' })).toContainText('650.00 EUR');
  } finally {
    await Promise.all([employee.dispose(), colleague.dispose()]);
  }
});
