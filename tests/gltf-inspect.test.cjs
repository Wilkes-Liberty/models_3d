/**
 * @file
 * Rejects external glTF resources in the browser inspector without fetching them.
 */
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

function inspect(bytes) {
  const fetches = [];
  const Drupal = {};
  const script = fs.readFileSync(path.join(__dirname, '../js/gltf.js'), 'utf8');
  vm.runInNewContext(script, {
    Drupal,
    JSON,
    TextDecoder,
    DataView,
    Blob: class Blob {},
    URL: {
      createObjectURL: () => 'blob:local',
      revokeObjectURL: () => {},
    },
  });
  Drupal.models3d = {
    readBytes: async (url, limit) => {
      fetches.push({ url, limit });
      return bytes;
    },
  };
  return { Drupal, fetches };
}

test('embedded glTF JSON is accepted and never follows a second URL', async () => {
  const json = JSON.stringify({
    asset: { version: '2.0' },
    buffers: [
      {
        uri: 'data:application/octet-stream;base64,AAAAAAAA',
        byteLength: 6,
      },
    ],
    meshes: [{ primitives: [{ attributes: { POSITION: 0 } }] }],
  });
  const bytes = new TextEncoder().encode(json).buffer;
  const { Drupal, fetches } = inspect(bytes);
  const blob = await Drupal.models3dBlob(
    '/local.gltf',
    'gltf',
    new AbortController().signal,
  );
  assert.equal(blob, 'blob:local');
  assert.equal(fetches.length, 1);
  assert.equal(fetches[0].url, '/local.gltf');
});

test('an HTTP buffer URI is rejected before any extra download', async () => {
  const json = JSON.stringify({
    asset: { version: '2.0' },
    buffers: [{ uri: 'https://example.invalid/mesh.bin', byteLength: 36 }],
    meshes: [{ primitives: [{ attributes: { POSITION: 0 } }] }],
  });
  const bytes = new TextEncoder().encode(json).buffer;
  const { Drupal, fetches } = inspect(bytes);
  await assert.rejects(() =>
    Drupal.models3dBlob('/local.gltf', 'gltf', new AbortController().signal),
  );
  assert.equal(fetches.length, 1);
});
