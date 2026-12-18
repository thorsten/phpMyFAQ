import { expect, test } from './fixtures/test';
import { ADMIN } from './fixtures/seeded-data';

/**
 * A FAQ template from the administration to the answer of a new FAQ. The picker
 * writes into the Jodit editor, which only exists in a real browser.
 */
test.describe('FAQ templates', () => {
  test('a template can be created, inserted into an answer and deleted', async ({ page }) => {
    const name = `Recipe ${Date.now()}`;

    await page.goto('/admin/login');
    await page.locator('#faqusername').fill(ADMIN.user);
    await page.locator('#faqpassword').fill(ADMIN.password);
    await page.locator('button[type="submit"]').click();
    await expect(page.locator('#pmf-dashboard-metrics')).toBeVisible();

    // Create the template with the WYSIWYG editor.
    await page.goto('/admin/faq-templates');
    await page.locator('a[href="./faq-template/add"]').click();
    await page.locator('#pmf-faq-template-name').fill(name);
    await page.locator('.jodit-wysiwyg').click();
    await page.keyboard.type('Ingredients for four servings');
    await page.locator('#pmf-faq-template-submit').click();
    await page.waitForURL('**/admin/faq-templates');
    const row = page.locator('tr', { hasText: name });
    await expect(row).toBeVisible();

    // Insert it into the answer of a new FAQ; text that is already there stays.
    await page.goto('/admin/faq/add');
    const answer = page.locator('.jodit-wysiwyg').first();
    await answer.click();
    await page.keyboard.type('Written before. ');
    await page.locator('#pmf-faq-template').selectOption({ label: name });
    await expect(answer).toContainText('Written before.');
    await expect(answer).toContainText('Ingredients for four servings');
    await expect(page.locator('#pmf-faq-template')).toHaveValue('');

    // Delete the template; the editor no longer offers it.
    await page.goto('/admin/faq-templates');
    await row.locator('.pmf-delete-faq-template').click();
    await expect(page.locator('#pmf-delete-faq-template-name')).toHaveText(name);
    await page.locator('#pmf-delete-faq-template-action').click();
    await expect(row).toHaveCount(0);
    await page.goto('/admin/faq/add');
    await expect(page.locator('#pmf-faq-template option', { hasText: name })).toHaveCount(0);
  });
});
