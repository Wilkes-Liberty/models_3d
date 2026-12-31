/**
 * @file
 * Exercises the Media widget in isolation, without Drupal uploads or fetch.
 */
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

function widget(scene = false) {
  const Drupal = { behaviors: {}, t: (text) => text };
  const events = {};
  const hint = { textContent: '' };
  let alternative;
  const root = {
    dataset: { modelGuidance: scene ? 'scene' : 'single' },
    querySelector: (selector) => selector.includes('description') ? alternative : hint,
    addEventListener: (name, callback) => { events[name] = callback; },
  };
  const code = fs.readFileSync(path.join(__dirname, '../js/upload-guidance.js'), 'utf8');
  vm.runInNewContext(code, { Drupal, once: () => [root], TextDecoder });
  Drupal.behaviors.modelGuidance.attach({});
  return {
    hint,
    choose: (name, bytes) => events.change({
      target: { type: 'file', files: [Object.assign(new Blob([bytes]), { name })] },
    }),
    describe(value) {
      alternative = { value };
      events.input({ target: alternative });
    },
  };
}

test('OBJ guidance distinguishes material commands from comments', async () => {
  const form = widget();
  await form.choose('design.OBJ', '# mtllib unused.mtl\nv 1 2 3\nusemtl metal');
  assert.match(form.hint.textContent, /material/);
  await form.choose('plain.obj', '# usemtl commented');
  assert.doesNotMatch(form.hint.textContent, /material/);
});

test('only offer a scene when available, and clear the alternative prompt as editors type', async () => {
  const form = widget(true);
  await form.choose('parts.obj', 'o left\no right\n');
  assert.match(form.hint.textContent, /3D scene/);
  form.describe(' ');
  assert.match(form.hint.textContent, /text alternative/);
  form.describe('Two brackets');
  assert.match(form.hint.textContent, /3D scene/);
  assert.doesNotMatch(form.hint.textContent, /text alternative/);
  const restricted = widget();
  await restricted.choose('parts.obj', 'o left\no right\n');
  assert.doesNotMatch(restricted.hint.textContent, /3D scene/);
  assert.match(restricted.hint.textContent, /vertices/);
  await form.choose('single.obj', 'o top\nv 1 1 1\nf 1 2 3');
  assert.match(form.hint.textContent, /vertices/);
});

test('external resources are flagged in JSON and binary containers without reading them', async () => {
  const form = widget();
  const json = JSON.stringify({ images: [{ uri: 'pattern.png' }] });
  await form.choose('a.gltf', json);
  assert.match(form.hint.textContent, /embed/i);
  const header = Buffer.alloc(20);
  header.write('glTF');
  header.writeUInt32LE(2, 4);
  header.writeUInt32LE(json.length, 12);
  header.write('JSON', 16);
  await form.choose('b.glb', Buffer.concat([header, Buffer.from(json)]));
  assert.match(form.hint.textContent, /embed/i);
  await form.choose('c.gltf', '{"buffers":[{"uri":"data:application/octet-stream;base64,AA=="}]}');
  assert.equal(form.hint.textContent, '');
  await form.choose('d.glb', 'glTF');
  assert.equal(form.hint.textContent, '');
});
