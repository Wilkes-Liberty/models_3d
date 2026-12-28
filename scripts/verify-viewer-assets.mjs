#!/usr/bin/env node
/**
 * @file
 * Builds viewer assets twice from the lockfile and compares hashes.
 *
 * Usage: node scripts/verify-viewer-assets.mjs
 * Optional: VERIFY_OFFLINE=1 to retry from the npm cache without the network.
 */
import { createHash } from 'node:crypto';
import { execFileSync } from 'node:child_process';
import { readdirSync, readFileSync, rmSync, statSync } from 'node:fs';
import { join } from 'node:path';

const root = new URL('..', import.meta.url).pathname.replace(/\/$/, '');
const vendor = join(root, 'js/vendor');
const required = [
  'three.js',
  'three.core.min.js',
  'OBJLoader.js',
  'STLLoader.js',
  'babylon.js',
  'vtk.js',
  'model-viewer.js',
  'LICENSE.txt',
  'BABYLON-LICENSE.md',
  'VTK-LICENSE.txt',
  'MODEL-VIEWER-LICENSE.txt',
  'NOTICE.txt',
];

function run(args, env = {}) {
  execFileSync(args[0], args.slice(1), {
    cwd: root,
    stdio: 'inherit',
    env: { ...process.env, ...env },
  });
}

function hashes() {
  const files = {};
  for (const name of readdirSync(vendor).sort()) {
    const path = join(vendor, name);
    if (!statSync(path).isFile()) {
      continue;
    }
    files[name] = createHash('sha256').update(readFileSync(path)).digest('hex');
  }
  for (const name of required) {
    if (!files[name]) {
      throw new Error('Missing built file: ' + name);
    }
  }
  return files;
}

rmSync(vendor, { recursive: true, force: true });
run(['npm', 'ci', '--ignore-scripts', '--no-fund', '--no-audit']);
run(['npm', 'run', 'build']);
const first = hashes();
run(['npm', 'run', 'build']);
const second = hashes();
if (JSON.stringify(first) !== JSON.stringify(second)) {
  throw new Error('A second build from the same lockfile produced different hashes.');
}

if (process.env.VERIFY_OFFLINE === '1') {
  rmSync(join(root, 'node_modules'), { recursive: true, force: true });
  rmSync(vendor, { recursive: true, force: true });
  run(['npm', 'ci', '--ignore-scripts', '--offline', '--no-fund', '--no-audit']);
  run(['npm', 'run', 'build']);
  const offline = hashes();
  if (JSON.stringify(first) !== JSON.stringify(offline)) {
    throw new Error('An offline rebuild from the npm cache produced different hashes.');
  }
}

process.stdout.write(JSON.stringify({ hashes: first, files: Object.keys(first) }, null, 2) + '\n');
