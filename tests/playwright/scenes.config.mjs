import { defineConfig } from '@playwright/test';

// Scene fixtures use local viewer assets and need no Drupal site.
export default defineConfig({
  testDir: '.',
  testMatch: 'scene.spec.mjs',
  workers: 1,
  timeout: 60000,
  reporter: 'list',
  use: {
    launchOptions: {
      args: ['--enable-unsafe-swiftshader', '--disable-background-networking'],
    },
  },
});
