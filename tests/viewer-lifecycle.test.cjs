/**
 * @file
 * Verifies controls, cancellation and byte limits without a rendering engine.
 */
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const { setImmediate: nextTurn } = require('node:timers/promises');
const vm = require('node:vm');

function run(name, globals) {
  const script = fs.readFileSync(path.join(__dirname, '../js', name), 'utf8');
  vm.runInNewContext(script, globals);
}

function viewerFixture() {
  class Element extends EventTarget {
    constructor() {
      super();
      this.children = [];
      this.dataset = {};
      this.style = {};
      this.attributes = {};
      this.messages = [];
      this.download = { href: '/test.obj' };
      this.orbit = { theta: 0, phi: 1, radius: 3 };
      this.target = { x: 0, y: 0, z: 0 };
    }

    set textContent(value) {
      this.messages.push(value);
    }

    get textContent() {
      return this.messages.at(-1);
    }

    matches(selector) {
      return !!this.dataset.renderer && selector === '.models-3d';
    }

    querySelectorAll(selector) {
      return this.children.filter((child) => child.matches(selector));
    }

    querySelector(selector) {
      return selector === '.models-3d__download' ? this.download : null;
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

    setAttribute(name, value) {
      this.attributes[name] = value;
    }

    getAttribute(name) {
      return this.attributes[name];
    }

    getCameraOrbit() {
      return this.orbit;
    }

    getCameraTarget() {
      return this.target;
    }

    jumpCameraToGoal() {
      this.position = [this.cameraOrbit, this.cameraTarget];
    }

    click() {
      this.dispatchEvent(new Event('click'));
    }
  }

  const root = new Element();
  root.dataset = { renderer: 'three', format: 'obj' };
  const requests = [];
  const Drupal = {
    behaviors: {},
    t: (text, args = {}) => text.replace('@percent', args['@percent']),
    models3dBlob: async () => 'blob:local',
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
  const observers = new Set();
  const readBytes = Drupal.models3d.readBytes;
  run('model-bytes.js', { Drupal });
  Drupal.models3d.readBytes = readBytes;
  run('viewer.js', {
    customElements: { get: () => Element },
    ResizeObserver: function ResizeObserver(callback) {
      this.observe = () => observers.add(callback);
      this.disconnect = () => observers.delete(callback);
    },
    AbortController,
    matchMedia: () => ({ matches: false }),
    document: { createElement: () => new Element() },
    Drupal,
    once,
    drupalSettings: {},
  });
  return {
    behavior: Drupal.behaviors.models3d,
    root,
    requests,
    observers,
    Element,
  };
}

test('a root placement can be attached, canceled, retried and unloaded', async () => {
  const { behavior, root, requests } = viewerFixture();
  behavior.attach(root);
  assert.equal(root.children.length, 1);
  assert.equal(root.children[0].className, 'models-3d__controls');
  assert.equal(root.dataset.reducedMotion, 'false');
  const [status, button] = root.children[0].children;
  button.click();
  assert.equal(requests.length, 1);
  assert.match(button.textContent, /Cancel/);
  button.click();
  assert.equal(requests[0].aborted, true);
  button.click();
  await nextTurn();
  assert.equal(requests.length, 2);
  assert.match(status.textContent, /Loading/);
  behavior.detach(root, {}, 'serialize');
  assert.equal(requests[1].aborted, false);
  behavior.detach(root, {}, 'unload');
  assert.equal(requests[1].aborted, true);
  assert.equal(root.children.length, 0);
});

test('controls announce zoom, pan limits and reset only in the active viewer', async () => {
  const { behavior, observers, Element } = viewerFixture();
  const load = async (event = 'load') => {
    const root = new Element();
    root.dataset = { renderer: 'google', loading: 'immediate' };
    behavior.attach(root);
    await nextTurn();
    const { children } = root.children[0];
    const [status, , model] = children;
    model.dispatchEvent(new Event(event));
    await nextTurn();
    assert.equal(status.getAttribute('role'), 'status');
    const click = (name, times = 1) => {
      const control = children.find((child) => child.textContent === name);
      for (let i = 0; i < times; i += 1) control.click();
    };
    return { root, status, model, click };
  };
  const { root, status, click, model } = await load();
  const other = await load();
  const failed = await load('error');
  assert.match(failed.status.textContent, /unavailable/);
  assert.match(status.textContent, /Model ready/);
  click('Zoom in');
  assert.equal(status.textContent, 'Zoom 120%.');
  click('Zoom in', 3);
  assert.equal(status.textContent, 'Maximum zoom, 200%.');
  const count = status.messages.length;
  click('Zoom in', 3);
  observers.forEach((resize) => resize());
  assert.equal(status.messages.length, count);
  click('Zoom out', 8);
  assert.equal(status.textContent, 'Minimum zoom, 50%.');
  click('Pan left', 5);
  assert.equal(status.textContent, 'Left pan limit reached.');
  click('Pan right');
  assert.equal(status.textContent, 'Panned right.');
  click('Pan right', 9);
  assert.equal(status.textContent, 'Right pan limit reached.');
  click('Reset view');
  assert.equal(status.textContent, 'View reset. Zoom 100%.');
  assert.deepEqual(model.position, ['0rad 1rad 3m', '0m 0m 0m']);
  assert.match(other.status.textContent, /Model ready/);
  assert.match(failed.status.textContent, /unavailable/);
  behavior.detach(root, {}, 'unload');
  click('Zoom in');
  assert.equal(status.textContent, 'View reset. Zoom 100%.');
});

test('reduced motion uses smaller steps and a distinct ready message', async () => {
  const { behavior, Element } = viewerFixture();
  const script = fs.readFileSync(path.join(__dirname, '../js/viewer.js'), 'utf8');
  const Drupal = {
    behaviors: {},
    t: (text) => text,
    models3dBlob: async () => 'blob:local',
    models3d: { readBytes: async () => new ArrayBuffer(8) },
  };
  const readBytes = Drupal.models3d.readBytes;
  run('model-bytes.js', { Drupal });
  Drupal.models3d.readBytes = readBytes;
  vm.runInNewContext(script, {
    customElements: { get: () => Element },
    ResizeObserver: function ResizeObserver() {
      this.observe = () => {};
      this.disconnect = () => {};
    },
    AbortController,
    matchMedia: (query) => ({ matches: String(query).includes('reduce') }),
    document: { createElement: () => new Element() },
    Drupal,
    once: (key, elements) => Array.from(elements),
    drupalSettings: {},
  });
  const root = new Element();
  root.dataset = { renderer: 'google', loading: 'immediate' };
  Drupal.behaviors.models3d.attach(root);
  await nextTurn();
  const { children } = root.children[0];
  const [status, , model] = children;
  model.dispatchEvent(new Event('load'));
  await nextTurn();
  assert.equal(root.dataset.reducedMotion, 'true');
  assert.match(status.textContent, /Reduced motion is on/);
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
  response = new Response(
    new ReadableStream({
      pull(controller) {
        controller.enqueue(new Uint8Array([1, 2]));
      },
      cancel() {
        canceled = true;
      },
    }),
  );
  await assert.rejects(Drupal.models3d.readBytes('/example', 3, signal));
  await nextTurn();
  assert.equal(canceled, true);
  const expectRejection = async (invalid) => {
    response = invalid;
    await assert.rejects(Drupal.models3d.readBytes('/example', 3, signal));
  };
  await expectRejection(new Response(null, { status: 404 }));
  await expectRejection(new Response(''));
  await expectRejection(
    new Response('x', { headers: { 'Content-Length': '4' } }),
  );
});
