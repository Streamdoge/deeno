import { defineConfig, devices } from '@playwright/test';

export default defineConfig({
  testDir: '.',
  workers: 1,
  timeout: 45_000,
  use: {
    baseURL: 'http://127.0.0.1:28498',
    trace: 'retain-on-failure',
  },
  webServer: {
    command: 'bash server.sh',
    url: 'http://127.0.0.1:28498',
    reuseExistingServer: false,
  },
  projects: [
    { name: 'chromium', testMatch: 'acceptance.spec.js', use: { ...devices['Desktop Chrome'] } },
    { name: 'firefox', testMatch: 'acceptance.spec.js', use: { ...devices['Desktop Firefox'] } },
    { name: 'webkit', testMatch: 'acceptance.spec.js', use: { ...devices['Desktop Safari'] } },
    { name: 'chromium-zoom', testMatch: 'zoom.spec.js', use: { browserName: 'chromium' } },
  ],
});
