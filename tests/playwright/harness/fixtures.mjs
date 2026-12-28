/**
 * @file
 * Builds the same synthetic triangle fixtures used by the PHP tests.
 */
import { Buffer } from 'node:buffer';

export function triangleObj() {
  return 'v 0 0 0\nv 1 0 0\nv 0 1 0\nf 1 2 3\n';
}

export function asciiStl() {
  return 'solid x\nfacet normal 0 0 1\nouter loop\nvertex 0 0 0\nvertex 1 0 0\nvertex 0 1 0\nendloop\nendfacet\nendsolid x\n';
}

export function binaryStl() {
  const buf = Buffer.alloc(84 + 50, 0x20);
  buf.writeUInt32LE(1, 80);
  const floats = [0, 0, 1, 0, 0, 0, 1, 0, 0, 0, 1, 0];
  floats.forEach((value, index) => {
    buf.writeFloatLE(value, 84 + index * 4);
  });
  buf.writeUInt16LE(0, 84 + 48);
  return buf;
}

function trianglePositions() {
  const buf = Buffer.alloc(36);
  const floats = [0, 0, 0, 1, 0, 0, 0, 1, 0];
  floats.forEach((value, index) => buf.writeFloatLE(value, index * 4));
  return buf;
}

function gltfDocument(bufferUri) {
  const positions = trianglePositions();
  return JSON.stringify({
    asset: { version: '2.0' },
    buffers: [
      {
        byteLength: positions.length,
        ...(bufferUri ? { uri: bufferUri } : {}),
      },
    ],
    bufferViews: [{ buffer: 0, byteLength: positions.length }],
    accessors: [
      {
        bufferView: 0,
        componentType: 5126,
        type: 'VEC3',
        count: 3,
        min: [0, 0, 0],
        max: [1, 1, 0],
      },
    ],
    meshes: [{ primitives: [{ attributes: { POSITION: 0 } }] }],
    nodes: [{ mesh: 0 }],
    scenes: [{ nodes: [0] }],
    scene: 0,
  });
}

export function triangleGltf() {
  const positions = trianglePositions();
  const uri =
    'data:application/octet-stream;base64,' + positions.toString('base64');
  return gltfDocument(uri);
}

export function triangleGlb() {
  const positions = trianglePositions();
  let json = gltfDocument();
  json += ' '.repeat((4 - (json.length % 4)) % 4);
  const jsonBuf = Buffer.from(json, 'utf8');
  const header = Buffer.alloc(12);
  header.write('glTF', 0);
  header.writeUInt32LE(2, 4);
  header.writeUInt32LE(28 + jsonBuf.length + positions.length, 8);
  const jsonChunk = Buffer.alloc(8);
  jsonChunk.writeUInt32LE(jsonBuf.length, 0);
  jsonChunk.write('JSON', 4);
  const binChunk = Buffer.alloc(8);
  binChunk.writeUInt32LE(positions.length, 0);
  binChunk.write('BIN\0', 4);
  return Buffer.concat([header, jsonChunk, jsonBuf, binChunk, positions]);
}

export const models = {
  'triangle.obj': Buffer.from(triangleObj()),
  'triangle.stl': Buffer.from(asciiStl()),
  'solid.stl': binaryStl(),
  'triangle.gltf': Buffer.from(triangleGltf()),
  'triangle.glb': triangleGlb(),
};
