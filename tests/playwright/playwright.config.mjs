import { defineConfig } from '@playwright/test';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = dirname(fileURLToPath(import.meta.url));

export default defineConfig({
  testDir: root,
  timeout: 60000,
  expect: { timeout: 20000 },
  fullyParallel: false,
  workers: 1,
  reporter: [['list']],
  use: {
    channel: 'chrome',
    headless: true,
    viewport: { width: 1024, height: 768 },
    launchOptions: {
      args: [
        '--use-gl=angle',
        '--use-angle=swiftshader',
        '--enable-webgl',
        '--ignore-gpu-blocklist',
        '--disable-gpu-sandbox',
      ],
    },
  },
  webServer: {
    command: 'node harness/server.mjs',
    cwd: root,
    url: 'http://127.0.0.1:4173/health',
    reuseExistingServer: !process.env.CI,
    timeout: 30000,
  },
  projects: [
    {
      name: 'viewer',
      testMatch: ['viewer.spec.mjs', 'scene.spec.mjs'],
      use: { baseURL: 'http://127.0.0.1:4173' },
    },
    {
      name: 'composite',
      testMatch: 'composite.spec.mjs',
    },
    {
      name: 'drupal',
      testMatch: 'drupal-placement.spec.mjs',
      use: { baseURL: process.env.DRUPAL_BASE_URL || 'http://127.0.0.1:8888' },
    },
  ],
});
