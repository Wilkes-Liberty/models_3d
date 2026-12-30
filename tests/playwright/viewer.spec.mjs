import { expect, test } from '@playwright/test';

function viewerPath(query) {
  return '/?' + new URLSearchParams(query).toString();
}

async function collectCsp(page) {
  const violations = [];
  page.on('console', (message) => {
    const text = message.text();
    if (/Content Security Policy|Refused to/.test(text)) {
      violations.push(text);
    }
  });
  page.on('pageerror', (error) => {
    violations.push(String(error));
  });
  return violations;
}

async function waitReady(page, pattern = /Model ready/) {
  await expect(
    page.locator('#primary .models-3d__controls > p[role="status"]'),
  ).toHaveText(pattern, { timeout: 45000 });
}

async function canvasLooksDrawn(page) {
  const canvas = page.locator('#primary canvas');
  await expect(canvas).toBeVisible();
  const webgl = await canvas.evaluate((node) => {
    const gl =
      node.getContext('webgl2', { preserveDrawingBuffer: true }) ||
      node.getContext('webgl', { preserveDrawingBuffer: true });
    return Boolean(gl);
  });
  expect(webgl).toBe(true);
  const shot = await canvas.screenshot();
  expect(shot.byteLength).toBeGreaterThan(1500);
}

test.describe('viewer engines under CSP', () => {
  for (const [renderer, format] of [
    ['three', 'obj'],
    ['three', 'stl'],
    ['babylon', 'obj'],
    ['babylon', 'stl'],
    ['vtk', 'obj'],
    ['vtk', 'stl'],
  ]) {
    test(`${renderer} draws ${format.toUpperCase()}`, async ({ page }) => {
      const csp = await collectCsp(page);
      const started = Date.now();
      await page.goto(
        viewerPath({ renderer, format, loading: 'immediate', binary: format === 'stl' ? '1' : '0' }),
      );
      await waitReady(page);
      await canvasLooksDrawn(page);
      expect(csp, csp.join('\n')).toEqual([]);
      test.info().annotations.push({
        type: 'load-ms',
        description: String(Date.now() - started),
      });
    });
  }

  for (const format of ['glb', 'gltf']) {
    test(`model-viewer loads ${format.toUpperCase()} from a blob URL`, async ({
      page,
    }) => {
      const csp = await collectCsp(page);
      await page.goto(
        viewerPath({ renderer: 'google', format, loading: 'immediate' }),
      );
      await waitReady(page);
      const viewer = page.locator('#primary model-viewer');
      await expect(viewer).toBeVisible();
      await viewer.focus();
      await expect(viewer).toBeFocused();
      await expect(viewer).toHaveRole('group');
      await expect(viewer).toHaveAccessibleName('Triangle');
      await expect(viewer).toHaveAccessibleDescription(/arrow keys to rotate/);
      await expect(viewer.getByRole('img', { name: 'Triangle' })).toBeVisible();
      const src = await viewer.evaluate((node) => node.src);
      expect(src).toMatch(/^blob:/);
      expect(
        csp.filter((line) => /Refused to connect|violates/.test(line)),
      ).toEqual([]);
    });
  }

  test('model-viewer keeps the download when CSP blocks blob fetches', async ({
    page,
  }) => {
    await page.goto(
      viewerPath({
        renderer: 'google',
        format: 'glb',
        loading: 'immediate',
        csp: 'no-blob',
      }),
    );
    await expect(
      page.locator('#primary .models-3d__controls > p[role="status"]'),
    ).toHaveText(/preview is unavailable/, { timeout: 20000 });
    await expect(page.locator('#primary .models-3d__download')).toBeVisible();
    await expect(page.getByText(/Right triangle in the XY plane/)).toBeVisible();
  });

  test('a missing Google bundle keeps the description and download', async ({
    page,
  }) => {
    await page.goto(
      viewerPath({ renderer: 'google', format: 'glb', missing: 'google' }),
    );
    await expect(page.getByRole('status')).toHaveText(/preview is unavailable/);
    await expect(page.locator('#primary canvas, #primary model-viewer')).toHaveCount(0);
    await expect(page.getByText(/Right triangle in the XY plane/)).toBeVisible();
    await expect(page.locator('#primary .models-3d__download')).toBeVisible();
  });

  test('an unavailable preview still exposes the download', async ({ page }) => {
    await page.goto(viewerPath({ missing: 'preview', format: 'obj' }));
    await expect(page.getByText(/preview is unavailable/)).toBeVisible();
    await expect(page.locator('#primary .models-3d__download')).toBeVisible();
    await expect(page.getByRole('button', { name: 'View in 3D' })).toHaveCount(0);
  });
});

test.describe('keyboard, width and reduced motion', () => {
  test('keyboard controls wrap at 320px', async ({ page }) => {
    await page.setViewportSize({ width: 320, height: 720 });
    await page.goto(viewerPath({ renderer: 'three', format: 'obj', loading: 'request' }));
    await page.getByRole('button', { name: 'View in 3D' }).focus();
    await expect(page.getByRole('button', { name: 'View in 3D' })).toBeFocused();
    await page.keyboard.press('Enter');
    await waitReady(page);
    await expect(page.getByRole('button', { name: 'Rotate left' })).toBeFocused();
    const rotate = page.getByRole('button', { name: 'Rotate left' });
    const box = await rotate.boundingBox();
    const parent = await page.locator('#primary').boundingBox();
    expect(box).not.toBeNull();
    expect(parent).not.toBeNull();
    expect(box.width).toBeGreaterThan(parent.width * 0.9);
    await page.keyboard.press('Enter');
    await page.getByRole('button', { name: 'Zoom in' }).focus();
    await page.keyboard.press('Enter');
    await expect(page.getByRole('status')).toHaveText('Zoom 120%.');
    await page.getByRole('button', { name: 'Reset view' }).focus();
    await page.keyboard.press('Enter');
    await expect(page.getByRole('status')).toHaveText('View reset. Zoom 100%.');
    await expect(page.locator('#primary canvas')).toBeVisible();
  });

  test('prefers-reduced-motion uses the reduced ready message', async ({
    page,
  }) => {
    await page.emulateMedia({ reducedMotion: 'reduce' });
    await page.goto(
      viewerPath({ renderer: 'three', format: 'obj', loading: 'immediate' }),
    );
    await waitReady(page, /Reduced motion is on/);
    await expect(page.locator('#primary')).toHaveAttribute(
      'data-reduced-motion',
      'true',
    );
  });

  test('French UI strings replace English control labels', async ({ page }) => {
    await page.goto(
      viewerPath({ renderer: 'three', format: 'obj', loading: 'request', lang: 'fr' }),
    );
    await expect(page.getByRole('button', { name: 'Voir en 3D' })).toBeVisible();
    await page.getByRole('button', { name: 'Voir en 3D' }).click();
    await waitReady(page, /Modèle prêt/);
    await expect(page.getByRole('button', { name: 'Rotation à gauche' })).toBeVisible();
    await expect(page.getByRole('button', { name: 'Zoom avant' })).toBeVisible();
    await expect(page.getByRole('button', { name: 'Réinitialiser la vue' })).toBeVisible();
    await page.getByRole('button', { name: 'Zoom avant' }).click();
    await expect(page.getByRole('status')).toHaveText(/Zoom 120/);
  });

  test('two models load and only the active viewer announces zoom', async ({
    page,
  }) => {
    const started = Date.now();
    await page.goto(
      viewerPath({
        renderer: 'three',
        format: 'obj',
        loading: 'immediate',
        dual: '1',
      }),
    );
    await expect(page.locator('#primary [role="status"]')).toHaveText(/Model ready/, {
      timeout: 45000,
    });
    await expect(page.locator('#secondary [role="status"]')).toHaveText(/Model ready/, {
      timeout: 45000,
    });
    const heap = await page.evaluate(() => performance.memory?.usedJSHeapSize || 0);
    await page.locator('#primary').getByRole('button', { name: 'Zoom in' }).click();
    await expect(page.locator('#primary [role="status"]')).toHaveText('Zoom 120%.');
    await expect(page.locator('#secondary [role="status"]')).toHaveText(/Model ready/);
    test.info().annotations.push({
      type: 'dual-load-ms',
      description: String(Date.now() - started),
    });
    test.info().annotations.push({
      type: 'js-heap',
      description: String(heap),
    });
    expect(Date.now() - started).toBeLessThan(45000);
  });
});

for (const [renderer, format] of [
  ['three', 'obj'],
  ['babylon', 'obj'],
  ['vtk', 'stl'],
  ['google', 'glb'],
]) {
  test(`${renderer} rotates by dragging and resets with the keyboard`, async ({ page }) => {
    await page.goto(viewerPath({ renderer, format, loading: 'immediate' }));
    await waitReady(page);
    const surface = page.locator('#primary canvas, #primary model-viewer').first();
    await surface.scrollIntoViewIfNeeded();
    const { x, y, width, height } = await surface.boundingBox();
    const original = await surface.screenshot();
    await page.mouse.move(x + width * 0.45, y + height * 0.5);
    await page.mouse.down();
    await page.mouse.move(x + width * 0.67, y + height * 0.38, { steps: 8 });
    await page.mouse.up();
    await expect.poll(async () => (await surface.screenshot()).equals(original)).toBe(false);
    await surface.press('Home');
    await expect(page.locator('#primary .models-3d__controls > p[role="status"]')).toHaveText(/View reset/);
  });
}
