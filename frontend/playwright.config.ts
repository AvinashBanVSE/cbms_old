import { defineConfig } from '@playwright/test'

export default defineConfig({
  testDir: './e2e',
  timeout: 30_000,
  expect: { timeout: 10_000 },
  fullyParallel: false,
  workers: Number(process.env.PW_WORKERS ?? 1),
  projects: [
    { name: 'foundation', testMatch: 'auth-25-foundation.spec.ts' },
    { name: 'populated', testIgnore: 'auth-25-foundation.spec.ts', dependencies: ['foundation'] },
  ],
  reporter: [['list'], ['json', { outputFile: './test-results/auth-25-results.json' }]],
  use: {
    baseURL: process.env.E2E_BASE_URL ?? 'http://127.0.0.1:3001',
    browserName: 'chromium',
    headless: true,
    trace: 'retain-on-failure',
  },
  webServer: process.env.E2E_SKIP_WEBSERVERS ? undefined : [
    {
      command: 'npm run dev -- --hostname 127.0.0.1 --port 3001',
      url: 'http://127.0.0.1:3001/pages/auth/login-v3',
      reuseExistingServer: true,
      timeout: 120_000,
      env: { BACKEND_URL: process.env.E2E_BACKEND_URL ?? 'http://127.0.0.1:19000' },
    },
  ],
})
