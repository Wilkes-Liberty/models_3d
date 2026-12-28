/**
 * @file
 * Serves the viewer harness under a production-like Content-Security-Policy.
 */
import { createReadStream, existsSync, statSync } from 'node:fs';
import { createServer } from 'node:http';
import { extname, join, normalize, relative, resolve, sep } from 'node:path';
import { fileURLToPath } from 'node:url';
import { models } from './fixtures.mjs';

const harnessDir = fileURLToPath(new URL('.', import.meta.url));
const playwrightDir = resolve(harnessDir, '..');
const moduleRoot = resolve(playwrightDir, '../..');
const port = Number(process.env.HARNESS_PORT || 4173);

const types = {
  '.html': 'text/html; charset=utf-8',
  '.js': 'text/javascript; charset=utf-8',
  '.mjs': 'text/javascript; charset=utf-8',
  '.css': 'text/css; charset=utf-8',
  '.obj': 'text/plain; charset=utf-8',
  '.stl': 'model/stl',
  '.gltf': 'model/gltf+json',
  '.glb': 'model/gltf-binary',
};

function cspFor(url) {
  const strict = url.searchParams.get('csp') === 'no-blob';
  return [
    "default-src 'none'",
    "script-src 'self' 'wasm-unsafe-eval'",
    strict ? "style-src 'self'" : "style-src 'self' 'unsafe-inline'",
    "img-src 'self' blob: data:",
    "media-src 'self' blob:",
    strict ? "connect-src 'self'" : "connect-src 'self' blob: data:",
    "worker-src 'self' blob:",
    "child-src 'self' blob:",
    "font-src 'none'",
    "object-src 'none'",
    "base-uri 'none'",
    "form-action 'none'",
    "frame-src 'none'",
  ].join('; ');
}

function inside(root, candidate) {
  const resolved = resolve(candidate);
  const rel = relative(root, resolved);
  return rel === '' || (!rel.startsWith('..') && !normalize(rel).startsWith(`..${sep}`));
}

function send(response, status, body, type = 'text/plain; charset=utf-8', csp = cspFor(new URL('http://127.0.0.1/'))) {
  const payload = Buffer.isBuffer(body) ? body : Buffer.from(body);
  response.writeHead(status, {
    'Content-Type': type,
    'Content-Length': payload.length,
    'Content-Security-Policy': csp,
    'X-Content-Type-Options': 'nosniff',
    'Cache-Control': 'no-store',
  });
  response.end(payload);
}

function sendFile(response, path, csp) {
  const type = types[extname(path)] || 'application/octet-stream';
  const size = statSync(path).size;
  response.writeHead(200, {
    'Content-Type': type,
    'Content-Length': size,
    'Content-Security-Policy': csp,
    'X-Content-Type-Options': 'nosniff',
    'Cache-Control': 'no-store',
  });
  createReadStream(path).pipe(response);
}

const server = createServer((request, response) => {
  const url = new URL(request.url, 'http://127.0.0.1');
  const csp = cspFor(url);
  if (url.pathname === '/health') {
    send(response, 200, 'ok', 'text/plain; charset=utf-8', csp);
    return;
  }
  if (url.pathname === '/' || url.pathname === '/index.html') {
    sendFile(response, join(harnessDir, 'index.html'), csp);
    return;
  }
  if (url.pathname.startsWith('/models/')) {
    const name = url.pathname.slice('/models/'.length);
    const body = models[name];
    if (!body) {
      send(response, 404, 'missing model', 'text/plain; charset=utf-8', csp);
      return;
    }
    send(response, 200, body, types[extname(name)] || 'application/octet-stream', csp);
    return;
  }

  const map = [
    ['/harness/', harnessDir],
    ['/js/', join(moduleRoot, 'js')],
    ['/css/', join(moduleRoot, 'css')],
  ];
  for (const [prefix, root] of map) {
    if (!url.pathname.startsWith(prefix)) {
      continue;
    }
    const candidate = join(root, url.pathname.slice(prefix.length));
    if (!inside(root, candidate) || !existsSync(candidate) || !statSync(candidate).isFile()) {
      send(response, 404, 'missing', 'text/plain; charset=utf-8', csp);
      return;
    }
    sendFile(response, candidate, csp);
    return;
  }
  send(response, 404, 'missing', 'text/plain; charset=utf-8', csp);
});

server.listen(port, '127.0.0.1', () => {
  process.stdout.write('Harness listening on http://127.0.0.1:' + port + '\n');
});
