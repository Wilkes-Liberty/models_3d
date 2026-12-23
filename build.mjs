import { mkdirSync, copyFileSync, readFileSync, writeFileSync } from 'node:fs';

const source = 'node_modules/three';
const output = 'js/vendor';
mkdirSync(output, { recursive: true });
copyFileSync(source + '/LICENSE', output + '/LICENSE.txt');
copyFileSync(source + '/build/three.module.min.js', output + '/three.js');
copyFileSync(
  source + '/build/three.core.min.js',
  output + '/three.core.min.js',
);

for (const addon of ['loaders/OBJLoader', 'loaders/STLLoader']) {
  const code = readFileSync(source + '/examples/jsm/' + addon + '.js', 'utf8');
  if (!code.includes("from 'three';")) {
    throw new Error('Review upstream imports in ' + addon);
  }
  const local = code.replaceAll("from 'three';", "from './three.js';");
  writeFileSync(output + '/' + addon.split('/')[1] + '.js', local);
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
copyFileSync(
  'node_modules/@google/model-viewer/dist/model-viewer.min.js',
  output + '/model-viewer.js',
);
copyFileSync(
  'node_modules/@google/model-viewer/LICENSE',
  output + '/MODEL-VIEWER-LICENSE.txt',
);
