import { test } from '@playwright/test';
import assert from 'node:assert/strict';
import { fileURLToPath } from 'node:url';
const sceneDir = fileURLToPath(
  new URL('../../modules/models_3d_scene', import.meta.url),
);
const vendorDir = sceneDir + '/../../js/vendor';
const obj =
  'v 1 0 0\nv 3 0 0\nv 3 2 0\nv 1 2 0\nv 1 0 2\nv 3 0 2\nv 3 2 2\nv 1 2 2\nf 1 2 3 4\nf 5 6 7 8\nf 1 5 6 2\nf 3 7 8 4\nf 1 5 8 4\nf 2 6 7 3\n';
function part(name, offset, scale, visible = true, opacity = 1) {
  return {
    file: name + '.obj',
    label: name,
    group: 'Parts',
    visible,
    color: '#005588',
    opacity,
    position: offset,
    rotation: [0, 0, 0],
    scale,
  };
}
function scene(parts) {
  return {
    version: 1,
    profile: 'standard',
    parts,
    views: [],
    notes: [],
    controls: { views: true, parts: true, cutaway: true, notes: true },
  };
}
test('Scene framing, saved views and undo survive extreme transforms', async ({
  page: p,
}) => {
  const errors = [];
  await p.setViewportSize({ width: 1120, height: 890 });
  p.on('pageerror', (e) => errors.push(e.message));
  await p.route('**/*', (r) => {
    const u = new URL(r.request().url());
    if (u.origin !== 'http://127.0.0.1:31457') {
      errors.push(u.origin);
      return r.abort();
    }
    if (u.pathname === '/')
      return r.fulfill({
        contentType: 'text/html',
        body: `<!DOCTYPE html><html lang="en"><meta charset="utf-8"><link rel="stylesheet" href="/scene.css"><body>
        <form><input type="hidden" name="scene_manifest"><div class="models-3d-scene"></div></form>
        <script>
        const Drupal={behaviors:{},t:(s,args={})=>Object.entries(args).reduce((a,[k,v])=>a.replaceAll(k,v),s)}, once=(name,els)=>els; once.remove=once;
        const orig = HTMLCanvasElement.prototype.getContext;
        HTMLCanvasElement.prototype.getContext=function(name,opts) {
           return orig.call(this,name,{...opts,preserveDrawingBuffer:true});
        };
        </script><script src="/model-bytes.js"></script><script src="/scene.js"></script></body></html>`,
      });
    if (u.pathname === '/scene.css')
      return r.fulfill({ path: sceneDir + '/css/scene.css' });
    if (u.pathname === '/model-bytes.js')
      return r.fulfill({ path: sceneDir + '/../../js/model-bytes.js' });
    if (u.pathname === '/scene.js')
      return r.fulfill({ path: sceneDir + '/js/scene.js' });
    if (u.pathname.startsWith('/vendor/'))
      return r.fulfill({
        path: vendorDir + '/' + u.pathname.split('/').at(-1),
        contentType: 'text/javascript',
      });
    if (u.pathname.endsWith('.obj'))
      return r.fulfill({ body: obj, contentType: 'text/plain' });
    errors.push(u.pathname);
    return r.abort();
  });
  const btn = (name) => p.getByRole('button', { name, exact: true });
  const show = async (manifest, edit = true) => {
    const config = {
      manifest,
      edit,
      vendor: '/vendor/',
      profiles: { standard: 'Default' },
      urls: Object.fromEntries(
        manifest.parts.map((x) => [x.file, '/part/' + x.file]),
      ),
    };
    await p.goto('http://127.0.0.1:31457/');
    await p.evaluate((config) => {
      document.querySelector('.models-3d-scene').dataset.scene =
        JSON.stringify(config);
      Drupal.behaviors.models3dScene.attach(document);
    }, config);
    if (!edit) await btn('View in 3D').click();
    await p.locator('[data-scene-state=ready]').waitFor();
  };
  const pixels = async () =>
    p.locator('canvas').evaluate(async (el) => {
      await new Promise((done) =>
        requestAnimationFrame(() => requestAnimationFrame(done)),
      );
      const gl = el.getContext('webgl2'),
        w = el.width,
        h = el.height;
      const data = new Uint8Array(w * h * 4);
      gl.readPixels(0, 0, w, h, gl.RGBA, gl.UNSIGNED_BYTE, data);
      let x0 = w,
        y0 = h,
        x1 = 0,
        y1 = 0,
        n = 0;
      for (let i = 0; i < w * h; i++)
        if (data[4 * i + 3] > 127) {
          const x = i % w,
            y = Math.floor(i / w);
          x0 = Math.min(x0, x);
          x1 = Math.max(x1, x);
          y0 = Math.min(y0, y);
          y1 = Math.max(y1, y);
          n++;
        }
      return { w, h, x0, x1, y0, y1, n };
    });
  const centered = async (tag) => {
    const d = await pixels();
    console.log(tag, JSON.stringify(d));
    assert.ok(
      d.n > 5000 && d.x0 > 0 && d.y0 > 0 && d.x1 < d.w - 1 && d.y1 < d.h - 1,
      tag + ' needs a visible model and margin',
    );
    assert.ok(
      Math.abs(d.x0 + d.x1 - d.w) < 4 && Math.abs(d.y0 + d.y1 - d.h) < 4,
      tag + ' should center the model',
    );
    return d;
  };
  await show(
    scene([
      part('Extreme', [1000000, -500000, 900000], 0.001),
      part('Hidden', [-20, 20, 0], 1, false),
      part('Transparent', [0, 0, 0], 1000, true, 0),
    ]),
  );
  const initial = await centered('Moved and scaled down');
  await btn('Fit visible').click();
  await centered('Fit visible');
  await p.locator('canvas').press('Home');
  assert.deepEqual(await pixels(), initial);
  await show(scene([part('Big', [750000, 12000, 400], 1000)]));
  await centered('Scaled up');
  await btn('Edit part').click();
  await p.getByLabel('Scale factor').fill('0.25');
  await p.getByLabel('Scale factor').blur();
  const edited = await centered('Resized in editor');
  await p.locator('canvas').press('ArrowRight');
  await p.locator('canvas').press('Shift+ArrowRight');
  await btn('Zoom in').click();
  await btn('Views & notes').click();
  await p.getByLabel('View name').fill('Angle');
  await btn('Save current view').click();
  const angle = await pixels();
  assert.notDeepEqual(edited, angle);
  const manifest = JSON.parse(
    await p.locator('[name=scene_manifest]').inputValue(),
  );
  assert.equal(manifest.views.length, 1);
  await show(manifest, false);
  assert.deepEqual(await pixels(), edited);
  await btn('Views & notes').click();
  await btn('Angle').click();
  assert.deepEqual(await pixels(), angle);
  await p.locator('canvas').press('Home');
  assert.deepEqual(await pixels(), edited);
  console.log(
    'Saved view and Home reproduced pixel bounds and area on reopen.',
  );
  const two = scene([
    part('Left', [-999998, 0, 0], 1),
    part('Right', [-999994, 0, 0], 1),
  ]);
  await show(two);
  const both = await centered('Two parts preserve shared coordinates');
  assert.ok((both.x1 - both.x0) / (both.y1 - both.y0) > 2.9);
  await btn('Hide all').click();
  assert.equal(
    await p.evaluate(() =>
      document
        .querySelector('form')
        .dispatchEvent(new Event('submit', { cancelable: true })),
    ),
    false,
  );
  await btn('Show all').click();
  assert.deepEqual(await pixels(), both);
  await btn('Undo').click();
  assert.equal((await pixels()).n, 0);
  await btn('Redo').click();
  assert.deepEqual(await pixels(), both);
  console.log('Empty scene save prevention, undo, redo passed.');
  const read = () => p.locator('[name=scene_manifest]').inputValue();
  const saved = await read();
  await btn('Suggestions').click();
  await btn('Try Side').click();
  assert.notDeepEqual(await pixels(), both);
  assert.equal(await read(), saved);
  await btn('Restore angle').click();
  assert.deepEqual(await pixels(), both);
  await btn('Add front, side and top views').click();
  assert.equal(JSON.parse(await read()).views.length, 3);
  await btn('Undo').click();
  assert.equal(await read(), saved);
  await btn('Parts').click();
  await btn('Show selected only').click();
  const single = await pixels();
  const changed = await read();
  assert.notDeepEqual(single, both);
  await btn('Compare original settings').click();
  assert.deepEqual(await pixels(), both);
  assert.equal(await read(), changed);
  await btn('Return to my edits').click();
  assert.deepEqual(await pixels(), single);
  await btn('Show all').click();
  await p.setViewportSize({ width: 320, height: 765 });
  await p.waitForFunction(() => document.querySelector('canvas').width < 320);
  const narrow = await centered('Narrow viewport');
  assert.ok(narrow.w <= 320);
  assert.deepEqual(errors, []);
});
