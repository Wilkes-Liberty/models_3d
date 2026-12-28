import { expect, test } from '@playwright/test';

const base = process.env.DRUPAL_BASE_URL;
const user = process.env.DRUPAL_USER || 'admin';
const pass = process.env.DRUPAL_PASS || 'admin';

test.skip(
  !base,
  'Set DRUPAL_BASE_URL to a site prepared by scripts/prepare-drupal.sh',
);

async function login(page) {
  await page.goto('/user/login');
  await page.locator('#edit-name').fill(user);
  await page.locator('#edit-pass').fill(pass);
  await page.locator('#edit-submit').click();
  await expect(page.getByRole('link', { name: /Log out/i })).toBeVisible();
}

test('Layout Builder lists the Media block for placement', async ({ page }) => {
  await login(page);
  await page.goto('/admin/structure/types/manage/page/display/default/layout');
  await expect(page.getByRole('link', { name: /Add block/i }).first()).toBeVisible();
  await page.getByRole('link', { name: /Add block/i }).first().click();
  await expect(page.getByText(/3D model from Media/)).toBeVisible({ timeout: 15000 });
});

test('Views UI can add the 3D model viewer field formatter', async ({ page }) => {
  await login(page);
  await page.goto('/admin/structure/views/view/model_catalog');
  await expect(page.getByRole('heading', { name: /Model catalog/ })).toBeVisible();
  await expect(page.locator('body')).toContainText(/Media: File/);
  await page.goto('/admin/structure/views/nojs/handler/model_catalog/default/field/field_media_file');
  await expect(page.locator('select[name="options[type]"]')).toContainText('3D model viewer');
});
