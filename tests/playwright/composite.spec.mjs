import { expect, test } from '@playwright/test';

// Use a published test scene. An optional service is never called here.
const url = process.env.COMPOSITE_URL;
test.skip(
  !url,
  'Set COMPOSITE_URL to a published scene with an approved inventory.',
);

async function launch(page) {
  await page.route('**/models-3d/generate/**', (route) => route.abort());
  await page.goto(url);
  const root = page.locator('.models-3d-composite').first();
  const part = (name) => root.locator('[data-part="cmp-' + name + '"]');
  await expect(root.locator('canvas')).toHaveCount(0);
  await root.locator('[data-part="launch"]').click();
  await expect(root).toHaveAttribute('data-state', 'ready');
  return { root, part };
}

test('manual input can be restored independently of autorotation', async ({
  page,
}) => {
  const { root, part } = await launch(page);
  const view = root.getByText('View controls and cutaway', { exact: true });
  await view.click();
  await part('orbit').click();
  for (const width of [
    320, 375, 412, 640, 641, 700, 980, 1024, 1060, 1280, 1440,
  ]) {
    await page.setViewportSize({ width, height: 950 });
    const overflow = await root.evaluate((el) =>
      [
        el,
        ...el.querySelectorAll(
          '.cmp-playback, .cmp-playback > div, .cmp-gestures-off, .cmp-options',
        ),
      ]
        .filter((node) => node.scrollWidth > node.clientWidth + 1)
        .map((node) => node.className),
    );
    expect(overflow).toEqual([]);
  }
  await view.click();
  await part('tab-parts').click();
  await part('use-default-parts').click();
  await expect(part('continue')).toBeFocused();
  await expect(part('enable-gestures')).toBeVisible();
  await part('enable-gestures').press('Enter');
  await expect(part('viewer')).toBeFocused();
  await expect(part('orbit')).toHaveAttribute('aria-pressed', 'true');
  await expect(part('autorotate')).toHaveAttribute('aria-pressed', 'false');

  // Check rendered output as well as the state of the buttons.
  const canvas = part('viewer').locator('canvas');
  await canvas.evaluate((el) => el.scrollIntoView({ block: 'center' }));
  const box = await canvas.boundingBox();
  const x = box.x + box.width / 2;
  const y = box.y + box.height / 2;
  await page.mouse.move(x, y);
  const before = await canvas.screenshot();
  await page.mouse.down();
  await page.mouse.move(x + 100, y + 45, { steps: 8 });
  await page.mouse.up();
  await expect
    .poll(async () => (await canvas.screenshot()).equals(before))
    .toBe(false);
  // Wait for any residual motion to settle before testing wheel zoom.
  let afterDrag = await canvas.screenshot();
  await expect
    .poll(async () => {
      const frame = await canvas.screenshot();
      const settled = frame.equals(afterDrag);
      afterDrag = frame;
      return settled;
    })
    .toBe(true);
  await page.mouse.wheel(0, -280);
  await expect
    .poll(async () => (await canvas.screenshot()).equals(afterDrag))
    .toBe(false);
});

test('undo and redo preserve the actual shape across parts', async ({
  page,
}) => {
  const { part } = await launch(page);
  await part('tab-parts').click();
  await part('use-ffd').click();
  await expect(part('ffd-isolate')).toBeVisible();
  await part('ffd-isolate').check();
  await part('points').selectOption('0');
  const x = Number(await part('x').inputValue());
  await part('x').fill(String(x + 1));
  await part('move').click();
  await part('undo').click();
  await part('ffd-accept').click();
  await expect(part('selected-parts')).toHaveText('Original parts');
  await part('back-parts').click();
  await part('use-ffd').click();
  await part('move').click();
  await expect(part('redo')).toBeEnabled();
  await part('redo').click();
  await part('ffd-transform').uncheck();
  await part('ffd-transform').check();
  await expect
    .poll(async () => Number(await part('x').inputValue()))
    .toBeCloseTo(x + 1, 4);
  await part('ffd-model').selectOption({ index: 1 });
  await expect(part('move')).toBeDisabled();
  await expect(part('x')).toHaveValue('');
  await part('ffd-accept').click();
  await expect(part('selected-parts')).toHaveText('Original parts, edited');
  await part('back-parts').click();
  await part('use-default-parts').click();
  await part('continue').click();
  await expect(part('selected-parts')).toHaveText('Original parts');
});
