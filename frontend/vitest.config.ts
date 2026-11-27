import path from 'path'

import { defineConfig } from 'vitest/config'

import react from '@vitejs/plugin-react'

// Approved active frontend application scope (first-party business code only):
// authorization client + views, role-approvals, first-party auth/onboarding/misc flows,
// shared hooks, store, utils and lib that the active app consumes.
// Excludes shadcn/admincn template demo scaffolding verified to carry no business or
// authorization logic (kanban/mail/chat/contact apps, dashboards, datatables, forms,
// user-profile/user-settings/faq/pricing settings demos, empty-state), third-party shadcn
// UI primitives (`src/components/ui`), `src/fake-db`, template icon bundles, and the
// `*-contract.ts` modules already enforced by the authorization-contract suite.
export default defineConfig({
  plugins: [react()],
  resolve: {
    alias: { '@': path.resolve(__dirname, './src') },
  },
  test: {
    environment: 'jsdom',
    globals: true,
    setupFiles: ['./vitest.setup.ts'],
    include: ['src/**/*.test.tsx', 'src/**/*.test.ts'],
    coverage: {
      provider: 'v8',
      reporter: ['text', 'json-summary', 'lcov'],
      reportsDirectory: './coverage-frontend',
      all: true,
      include: [
        'src/views/apps/authorization/**/*.{ts,tsx}',
        'src/views/role-approvals/**/*.{ts,tsx}',
        'src/views/pages/auth/**/*.{ts,tsx}',
        'src/views/pages/onboarding/**/*.{ts,tsx}',
        'src/views/pages/misc/**/*.{ts,tsx}',
        'src/components/shared/**/*.{ts,tsx}',
        'src/components/layout/**/*.{ts,tsx}',
      ],
      exclude: [
        'src/components/ui/**',
        'src/fake-db/**',
        'src/**/*-contract.ts',
        'src/**/*.test.{ts,tsx}',
        'src/**/icons/**',
        'coverage/**',
      ],
      thresholds: {
        statements: 90,
        branches: 90,
        functions: 90,
        lines: 90,
      },
    },
  },
})
