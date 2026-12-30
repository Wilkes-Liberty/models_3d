#!/usr/bin/env node
/**
 * @file
 * Builds viewer assets twice from the lockfile and compares hashes.
 *
 * Usage: node scripts/verify-viewer-assets.mjs
 * Optional: VERIFY_OFFLINE=1 rebuilds from a populated local npm cache
 * with the network refused (`npm ci --offline`).
 */
import { createHash } from 'node:crypto';
import { execFileSync } from 'node:child_process';
import {
  existsSync,
  mkdirSync,
  readdirSync,
  readFileSync,
  rmSync,
  statSync,
} from 'node:fs';
import { join } from 'node:path';

const root = new URL('..', import.meta.url).pathname.replace(/\/$/, '');
const vendor = join(root, 'js/vendor');
const cache = process.env.npm_config_cache || join(root, '.npm-verify-cache');
const pkg = JSON.parse(readFileSync(join(root, 'package.json'), 'utf8'));
const lock = JSON.parse(readFileSync(join(root, 'package-lock.json'), 'utf8'));
const required = [
  'three.js',
  'three.core.min.js',
  'OBJLoader.js',
  'STLLoader.js',
  'OrbitControls.js',
  'TransformControls.js',
  'STLExporter.js',
  'babylon.js',
  'vtk.js',
  'model-viewer.js',
  'decoders/LICENSE.txt',
  'decoders/basis/NOTICE.txt',
  'decoders/draco/draco_decoder.js',
  'decoders/draco/draco_decoder.wasm',
  'decoders/draco/draco_wasm_wrapper.js',
  'decoders/basis/basis_transcoder.js',
  'decoders/basis/basis_transcoder.wasm',
  'LICENSE.txt',
  'BABYLON-LICENSE.md',
  'VTK-LICENSE.txt',
  'MODEL-VIEWER-LICENSE.txt',
  'NOTICE.txt',
];

function lockedVersion(name) {
  const entry = lock.packages?.['node_modules/' + name];
  if (!entry?.version) {
    throw new Error('package-lock.json is missing ' + name);
  }
  return entry.version;
}

function run(args, extraEnv = {}) {
  execFileSync(args[0], args.slice(1), {
    cwd: root,
    stdio: 'inherit',
    env: {
      ...process.env,
      npm_config_cache: cache,
      npm_config_fund: 'false',
      npm_config_audit: 'false',
      ...extraEnv,
    },
  });
}

function collectFiles(directory, prefix = '') {
  const files = {};
  for (const name of readdirSync(directory).sort()) {
    const path = join(directory, name);
    const relative = prefix ? prefix + '/' + name : name;
    if (statSync(path).isDirectory()) {
      Object.assign(files, collectFiles(path, relative));
      continue;
    }
    const bytes = readFileSync(path);
    if (name.endsWith('.js') && /sourceMappingURL=/.test(bytes.toString('utf8'))) {
      throw new Error(relative + ' still points at a source map');
    }
    files[relative] = createHash('sha256').update(bytes).digest('hex');
  }
  return files;
}

function hashes() {
  const files = collectFiles(vendor);
  for (const name of required) {
    if (!files[name]) {
      throw new Error('Missing built file: ' + name);
    }
  }
  return files;
}

function assertNotice() {
  const notice = readFileSync(join(vendor, 'NOTICE.txt'), 'utf8');
  const expected = [
    ['three', lockedVersion('three')],
    ['@babylonjs/core', lockedVersion('@babylonjs/core')],
    ['@babylonjs/loaders', lockedVersion('@babylonjs/loaders')],
    ['@kitware/vtk.js', lockedVersion('@kitware/vtk.js')],
    ['@google/model-viewer', lockedVersion('@google/model-viewer')],
  ];
  for (const [name, version] of expected) {
    if (!notice.includes(name + ' ' + version + ' ')) {
      throw new Error(
        'NOTICE.txt is missing the lockfile version for ' + name + ' ' + version,
      );
    }
  }
  for (const file of [
    'LICENSE.txt',
    'BABYLON-LICENSE.md',
    'VTK-LICENSE.txt',
    'MODEL-VIEWER-LICENSE.txt',
  ]) {
    if (!notice.includes(file)) {
      throw new Error('NOTICE.txt is missing license file ' + file);
    }
  }
  for (const [folder, label] of [
    ['draco', 'Draco glTF decoder'],
    ['basis', 'Basis Universal transcoder'],
  ]) {
    const readme = readFileSync(
      join(root, 'node_modules/three/examples/jsm/libs', folder, 'README.md'),
      'utf8',
    );
    if (
      !readme.includes('Apache License 2.0') ||
      !notice.includes(label + ' (Apache-2.0) — decoders/LICENSE.txt')
    ) {
      throw new Error('Review the upstream license and notice for ' + label);
    }
  }
  if (
    !notice.includes('decoders/basis/NOTICE.txt') ||
    !readFileSync(join(vendor, 'decoders/basis/NOTICE.txt')).equals(
      readFileSync(join(root, 'licenses/BASIS-NOTICE.txt')),
    )
  ) {
    throw new Error('The Basis Universal attribution notice is missing or changed.');
  }
  if (pkg.dependencies.three !== lockedVersion('three')) {
    throw new Error('package.json and package-lock.json disagree on three.');
  }
}

function cacheIsPopulated() {
  if (!existsSync(cache)) {
    return false;
  }
  const entries = readdirSync(cache);
  return entries.some((name) => name !== '_logs' && name !== '_update-notifier-last-checked');
}

mkdirSync(cache, { recursive: true });
rmSync(vendor, { recursive: true, force: true });
run(['npm', 'ci', '--ignore-scripts', '--no-fund', '--no-audit']);
if (!cacheIsPopulated()) {
  throw new Error('npm ci did not populate the local cache at ' + cache);
}
run(['npm', 'run', 'build']);
assertNotice();
const first = hashes();
const firstNotice = readFileSync(join(vendor, 'NOTICE.txt'), 'utf8');
run(['npm', 'run', 'build']);
assertNotice();
const second = hashes();
if (JSON.stringify(first) !== JSON.stringify(second)) {
  throw new Error('A second build from the same lockfile produced different hashes.');
}
if (firstNotice !== readFileSync(join(vendor, 'NOTICE.txt'), 'utf8')) {
  throw new Error('A second build rewrote js/vendor/NOTICE.txt.');
}

if (process.env.VERIFY_OFFLINE === '1') {
  rmSync(join(root, 'node_modules'), { recursive: true, force: true });
  rmSync(vendor, { recursive: true, force: true });
  if (!cacheIsPopulated()) {
    throw new Error('Refusing an offline rebuild because the npm cache is empty.');
  }
  // Refuse the registry even if a caller forgets --offline.
  run(
    ['npm', 'ci', '--ignore-scripts', '--offline', '--no-fund', '--no-audit'],
    {
      npm_config_offline: 'true',
      npm_config_prefer_offline: 'true',
      HTTP_PROXY: 'http://127.0.0.1:9',
      HTTPS_PROXY: 'http://127.0.0.1:9',
      http_proxy: 'http://127.0.0.1:9',
      https_proxy: 'http://127.0.0.1:9',
      npm_config_registry: 'http://127.0.0.1:9',
    },
  );
  run(['npm', 'run', 'build'], { npm_config_offline: 'true' });
  assertNotice();
  const offline = hashes();
  if (JSON.stringify(first) !== JSON.stringify(offline)) {
    throw new Error('An offline rebuild from the npm cache produced different hashes.');
  }
  if (firstNotice !== readFileSync(join(vendor, 'NOTICE.txt'), 'utf8')) {
    throw new Error('The offline rebuild rewrote js/vendor/NOTICE.txt.');
  }
}

process.stdout.write(
  JSON.stringify(
    {
      hashes: first,
      files: Object.keys(first),
      cache,
      offline: process.env.VERIFY_OFFLINE === '1',
    },
    null,
    2,
  ) + '\n',
);
