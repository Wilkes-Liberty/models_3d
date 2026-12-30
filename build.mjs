import {
  copyFileSync,
  mkdirSync,
  readFileSync,
  readdirSync,
  statSync,
  writeFileSync,
} from 'node:fs';
import { join } from 'node:path';

const source = 'node_modules/three';
const output = 'js/vendor';
const pkg = JSON.parse(readFileSync('package.json', 'utf8'));
mkdirSync(output, { recursive: true });

function writeJs(path, code) {
  writeFileSync(path, stripSourceMaps(code));
}

function copyJs(from, to) {
  writeJs(to, readFileSync(from, 'utf8'));
}

function stripSourceMaps(code) {
  return code.replace(/^[ \t]*\/\/[#@][ \t]*sourceMappingURL=.*$/gm, '').trimEnd() + '\n';
}

copyFileSync(source + '/LICENSE', output + '/LICENSE.txt');
copyJs(source + '/build/three.module.min.js', output + '/three.js');
copyJs(source + '/build/three.core.min.js', output + '/three.core.min.js');

for (const addon of ['loaders/OBJLoader', 'loaders/STLLoader', 'controls/OrbitControls', 'controls/TransformControls', 'exporters/STLExporter']) {
  const code = readFileSync(source + '/examples/jsm/' + addon + '.js', 'utf8');
  if (!code.includes("from 'three';")) {
    throw new Error('Review upstream imports in ' + addon);
  }
  const local = code.replaceAll("from 'three';", "from './three.js';");
  writeJs(output + '/' + addon.split('/')[1] + '.js', local);
}

// Package a separate browser module. Only Babylon.js placements import it.
const { build } = await import('esbuild');
await build({
  entryPoints: ['js/babylon.mjs'],
  bundle: true,
  format: 'esm',
  minify: true,
  outfile: output + '/babylon.js',
});
copyFileSync(
  'node_modules/@babylonjs/core/license.md',
  output + '/BABYLON-LICENSE.md',
);

await build({
  entryPoints: ['js/vtk.mjs'],
  bundle: true,
  format: 'esm',
  minify: true,
  outfile: output + '/vtk.js',
});
copyFileSync(
  'node_modules/@kitware/vtk.js/LICENSE',
  output + '/VTK-LICENSE.txt',
);
copyJs(
  'node_modules/@google/model-viewer/dist/model-viewer.min.js',
  output + '/model-viewer.js',
);
copyFileSync(
  'node_modules/@google/model-viewer/LICENSE',
  output + '/MODEL-VIEWER-LICENSE.txt',
);

const decoderRoot = output + '/decoders';
mkdirSync(decoderRoot + '/draco', { recursive: true });
mkdirSync(decoderRoot + '/basis', { recursive: true });
// Both decoder READMEs in Three.js identify Apache 2.0. The bundled
// model-viewer license has the same text as the upstream license.
copyFileSync(
  'node_modules/@google/model-viewer/LICENSE',
  decoderRoot + '/LICENSE.txt',
);
// https://github.com/BinomialLLC/basis_universal/blob/7ed3d733fde74ca9d857097a2ec3b0ee0da9f7e0/NOTICE
copyFileSync('licenses/BASIS-NOTICE.txt', decoderRoot + '/basis/NOTICE.txt');
copyJs(
  source + '/examples/jsm/libs/draco/gltf/draco_decoder.js',
  decoderRoot + '/draco/draco_decoder.js',
);
copyFileSync(
  source + '/examples/jsm/libs/draco/gltf/draco_decoder.wasm',
  decoderRoot + '/draco/draco_decoder.wasm',
);
copyJs(
  source + '/examples/jsm/libs/draco/gltf/draco_wasm_wrapper.js',
  decoderRoot + '/draco/draco_wasm_wrapper.js',
);
copyJs(
  source + '/examples/jsm/libs/basis/basis_transcoder.js',
  decoderRoot + '/basis/basis_transcoder.js',
);
copyFileSync(
  source + '/examples/jsm/libs/basis/basis_transcoder.wasm',
  decoderRoot + '/basis/basis_transcoder.wasm',
);

function stripBuiltMaps(directory) {
  for (const name of readdirSync(directory)) {
    const path = join(directory, name);
    if (statSync(path).isDirectory()) {
      stripBuiltMaps(path);
      continue;
    }
    if (!name.endsWith('.js')) {
      continue;
    }
    writeJs(path, readFileSync(path, 'utf8'));
  }
}
stripBuiltMaps(output);

writeFileSync(
  output + '/NOTICE.txt',
  [
    'Local viewer assets built from package-lock.json.',
    'Do not deploy node_modules. Keep these license files with the bundles.',
    '',
    `three ${pkg.dependencies.three} (MIT) — LICENSE.txt`,
    `@babylonjs/core ${pkg.dependencies['@babylonjs/core']} (Apache-2.0) — BABYLON-LICENSE.md`,
    `@babylonjs/loaders ${pkg.dependencies['@babylonjs/loaders']} (Apache-2.0) — BABYLON-LICENSE.md`,
    `@kitware/vtk.js ${pkg.dependencies['@kitware/vtk.js']} (BSD-3-Clause) — VTK-LICENSE.txt`,
    `@google/model-viewer ${pkg.dependencies['@google/model-viewer']} (Apache-2.0) — MODEL-VIEWER-LICENSE.txt`,
    'The following files come from three/examples/jsm/libs.',
    'Draco glTF decoder (Apache-2.0) — decoders/LICENSE.txt',
    'https://github.com/google/draco',
    'Basis Universal transcoder (Apache-2.0) — decoders/LICENSE.txt and decoders/basis/NOTICE.txt',
    'https://github.com/BinomialLLC/basis_universal',
    `esbuild ${pkg.devDependencies.esbuild} is a build tool and is not shipped in js/vendor.`,
    '',
  ].join('\n'),
);
