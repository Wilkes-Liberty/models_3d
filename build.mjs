import { mkdirSync, copyFileSync, readFileSync, writeFileSync } from 'node:fs';

const source = 'node_modules/three';
const output = 'js/vendor';
const pkg = JSON.parse(readFileSync('package.json', 'utf8'));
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

writeFileSync(
  output + '/NOTICE.txt',
  [
    'Local viewer assets built from package-lock.json.',
    'Do not deploy node_modules. Keep these license files with the bundles.',
    '',
    `three ${pkg.dependencies.three} (MIT) — LICENSE.txt`,
    `@babylonjs/core ${pkg.dependencies['@babylonjs/core']} (Apache-2.0) — BABYLON-LICENSE.md`,
    `@kitware/vtk.js ${pkg.dependencies['@kitware/vtk.js']} (BSD-3-Clause) — VTK-LICENSE.txt`,
    `@google/model-viewer ${pkg.dependencies['@google/model-viewer']} (Apache-2.0) — MODEL-VIEWER-LICENSE.txt`,
    `esbuild ${pkg.devDependencies.esbuild} is a build tool and is not shipped in js/vendor.`,
    '',
  ].join('\n'),
);
