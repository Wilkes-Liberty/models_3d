/**
 * @file
 * Verifies cancellation and transfer limits without loading a rendering engine.
 */
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

function run(name, globals) {
  const script = fs.readFileSync(path.join(__dirname, '../js', name), 'utf8');
  vm.runInNewContext(script, globals);
}

test('a root placement can be attached, canceled, retried and unloaded', async () => {
  class Element extends EventTarget {
    constructor() {
      super();
      this.children = [];
      this.dataset = {};
      this.style = {};
    }

    matches(selector) {
      return selector === '.models-3d';
    }

    querySelectorAll() {
      return [];
    }

    querySelector() {
      return { href: '/test.obj' };
    }

    append(child) {
      child.parent = this;
      this.children.push(child);
    }

    insertBefore(child) {
      this.append(child);
    }

    remove() {
      this.parent.children.splice(this.parent.children.indexOf(this), 1);
    }

    setAttribute() {}

    removeAttribute() {}

    click() {
      this.dispatchEvent(new Event('click'));
    }
  }

  const root = new Element();
  root.dataset = { renderer: 'three', format: 'obj' };
  const requests = [];
  const Drupal = {
    behaviors: {},
    t: (text) => text,
    models3d: {
      readBytes(url, limit, signal) {
        requests.push(signal);
        return new Promise((resolve, reject) => {
          signal.addEventListener('abort', () => reject(signal.reason));
        });
      },
    },
  };
  const once = (key, elements) => Array.from(elements);
  once.remove = once;
  run('viewer.js', {
    AbortController,
    document: { createElement: () => new Element() },
    Drupal,
    once,
    drupalSettings: {},
  });
  const behavior = Drupal.behaviors.models3d;
  behavior.attach(root);
  assert.equal(root.children.length, 1);
  const [status, button] = root.children[0].children;
  button.click();
  assert.equal(requests.length, 1);
  assert.match(button.textContent, /Cancel/);
  button.click();
  assert.equal(requests[0].aborted, true);
  button.click();
  await new Promise((resolve) => setImmediate(resolve));
  assert.equal(requests.length, 2);
  assert.match(status.textContent, /Loading/);
  behavior.detach(root, {}, 'serialize');
  assert.equal(requests[1].aborted, false);
  behavior.detach(root, {}, 'unload');
  assert.equal(requests[1].aborted, true);
  assert.equal(root.children.length, 0);
});

test('a stream without a length stops at the decoded byte limit', async () => {
  let canceled = false;
  let response;
  const Drupal = {};
  run('model-bytes.js', {
    Drupal,
    Response,
    TransformStream,
    fetch: async () => response,
  });
  const { signal } = new AbortController();
  response = new Response(new Uint8Array([1, 2, 3]));
  const bytes = await Drupal.models3d.readBytes('/example', 3, signal);
  assert.deepEqual(Array.from(new Uint8Array(bytes)), [1, 2, 3]);
  response = new Response(new ReadableStream({
    pull(controller) {
      controller.enqueue(new Uint8Array([1, 2]));
    },
    cancel() {
      canceled = true;
    },
  }));
  await assert.rejects(Drupal.models3d.readBytes('/example', 3, signal));
  await new Promise((resolve) => setImmediate(resolve));
  assert.equal(canceled, true);
  for (const invalid of [
    new Response(null, { status: 404 }),
    new Response(''),
    new Response('x', { headers: { 'Content-Length': '4' } }),
  ]) {
    response = invalid;
    await assert.rejects(Drupal.models3d.readBytes('/example', 3, signal));
  }
});
