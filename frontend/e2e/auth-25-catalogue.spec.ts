import { execFileSync } from 'node:child_process'

import { expect, test, type Page } from '@playwright/test'

type Identity = { id: string; code: string; email: string }
type Fixture = { portal: string; users: Record<'manager' | 'outsider', Identity> }

test.describe.configure({ mode: 'serial' })

function fixture(command: string, input: object = {}) {
  return JSON.parse(execFileSync('php', ['e2e/catalogue-fixture.php', command, JSON.stringify(input)], {
    env: { ...process.env, APP_ENV: 'testing', DB_CONNECTION: 'pgsql', DB_HOST: '127.0.0.1', DB_PORT: '5432', DB_DATABASE: 'cbms_group_eb_fresh', DB_USERNAME: 'cbmstest', DB_PASSWORD: 'cbmstest', BCRYPT_ROUNDS: '4', LOG_LEVEL: 'debug' },
    encoding: 'utf8',
  }))
}

async function login(page: Page, identity: Identity) {
  await page.goto('/pages/auth/login-v3')
  await page.getByLabel('User Code*').fill(identity.code)
  await page.getByLabel('Email, Username or Mobile Number*').fill(identity.email)
  await page.getByLabel('Password*').fill('Auth25-Catalogue-Password-879!')

  for (;;) {
    const pending = page.waitForResponse(response => response.url().endsWith('/api/v1/login') && response.request().method() === 'POST')

    await page.getByRole('button', { name: 'Sign In to CBM Portal' }).click()
    const response = await pending

    if (response.status() !== 429) {
      expect(response.status()).toBe(204)
      break
    }

    const seconds = Number(response.headers()['retry-after'] ?? '60')

    await new Promise(resolve => setTimeout(resolve, (Number.isFinite(seconds) ? seconds + 1 : 61) * 1000))
  }

  await expect(page.getByRole('status')).toContainText('Sign-in successful')
}

async function request(page: Page, path: string, method = 'GET', data?: object) {
  return page.evaluate(async ({ path, method, data }) => {
    const csrf = await (await fetch('/api/v1/csrf')).json()

    const response = await fetch(`/api/v1/${path}`, {
      method,
      headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf.token },
      body: data === undefined ? undefined : JSON.stringify(data),
    })

    return { status: response.status, body: await response.json().catch(() => null) }
  }, { path, method, data })
}

test.describe('AUTH-25 immutable catalogue and friendly labels', () => {
  let data: Fixture

  test.beforeAll(() => { data = fixture('create') })

  test('edits friendly permission name through browser without changing identity applicability or grants', async ({ page }) => {
    await login(page, data.users.manager)
    const before = fixture('state', { code: 'mapping.initiate' })

    await page.goto('/apps/permissions')
    await page.getByPlaceholder('Search permissions').fill(before.definition.name)
    const row = page.getByRole('row').filter({ hasText: before.definition.name })

    await expect(row).toHaveCount(1)
    await row.getByRole('button', { name: 'Edit', exact: true }).click()
    const editor = page.locator('form').filter({ has: page.getByRole('heading', { name: `Edit ${before.definition.name} · Version ${before.definition.version}` }) })
    const newName = `AUTH25 Start Mapping ${data.users.manager.code}`

    await expect(editor.getByText('Defined by the application. Not editable.')).toBeVisible()
    await editor.getByLabel('Name', { exact: true }).fill(newName)
    const response = page.waitForResponse(r => r.url().endsWith('/authorization/permissions/mapping.initiate') && r.request().method() === 'PUT')

    await editor.getByRole('button', { name: 'Submit change' }).click()
    expect((await response).status()).toBe(200)
    const after = fixture('state', { code: 'mapping.initiate' })

    expect(after.definition).toMatchObject({ id: before.definition.id, code: 'mapping.initiate', name: newName, active: before.definition.active, assignable: before.definition.assignable, version: before.definition.version + 1 })
    expect(after.applicability).toEqual(before.applicability)
    expect(after.grants).toEqual(before.grants)
    await page.getByPlaceholder('Search permissions').fill(newName)
    await expect(page.getByRole('row').filter({ hasText: newName })).toHaveCount(1)
    const restored = await request(page, 'authorization/permissions/mapping.initiate', 'PUT', { name: before.definition.name, active: before.definition.active, assignable: before.definition.assignable, expected_version: after.definition.version })

    expect(restored.status).toBe(200)
  })


  test('global inactive freeze suppresses live service access and preserves populated grants until reactivation', async ({ page }) => {
    await login(page, data.users.manager)
    const before = fixture('state', { code: 'service_catalogue.view' })

    expect((await request(page, 'services/categories')).status).toBe(200)
    await page.goto('/apps/permissions')
    await page.getByPlaceholder('Search permissions').fill(before.definition.name)
    await page.getByRole('row').filter({ hasText: before.definition.name }).getByRole('button', { name: 'Edit', exact: true }).click()
    const editor = page.locator('form').filter({ has: page.getByRole('heading', { name: `Edit ${before.definition.name} · Version ${before.definition.version}` }) })

    await editor.getByLabel('Active', { exact: true }).uncheck()
    await editor.getByLabel('Reason (required for availability changes)').fill('Verify inactive suppression with populated grants')
    const response = page.waitForResponse(r => r.url().endsWith('/authorization/permissions/service_catalogue.view') && r.request().method() === 'PUT')

    await editor.getByRole('button', { name: 'Submit change' }).click()
    expect((await response).status()).toBe(200)

    try {
      expect((await request(page, 'services/categories')).status).toBe(403)
      const frozen = fixture('state', { code: 'service_catalogue.view' })

      expect(frozen.definition.active).toBe(false)
      expect(frozen.portal_grants).toEqual(before.portal_grants)
      expect(frozen.applicability).toEqual(before.applicability)
      const role = await request(page, `entities/${data.portal}/roles`, 'POST', { name: 'Inactive catalogue assignment rejection', actions: ['service_catalogue.view'], grant_actions: [] })

      expect(role.status).toBe(422)
    } finally {
      const current = fixture('state', { code: 'service_catalogue.view' })
      const restored = await request(page, 'authorization/permissions/service_catalogue.view', 'PUT', { name: before.definition.name, active: true, assignable: before.definition.assignable, reason: 'Restore after inactive permission acceptance', expected_version: current.definition.version })

      expect(restored.status).toBe(200)
    }

    expect((await request(page, 'services/categories')).status).toBe(200)
    expect(fixture('state', { code: 'service_catalogue.view' }).portal_grants).toEqual(before.portal_grants)
  })

  test('rejects unauthorized catalogue mutations stale versions and runtime applicability writes without persisted side effects', async ({ page }) => {
    const before = fixture('state', { code: 'mapping.initiate' })
    const proposal = { name: before.definition.name, active: before.definition.active, assignable: before.definition.assignable, expected_version: before.definition.version }

    await login(page, data.users.outsider)
    await page.goto('/apps/permissions')
    await expect(page.getByText(/Catalogue management is unavailable/)).toBeVisible()
    expect((await request(page, 'authorization/permissions/mapping.initiate', 'PUT', { ...proposal, active: false, reason: 'Unauthorized change' })).status).toBe(403)
    expect(fixture('state', { code: 'mapping.initiate' })).toEqual(before)
    await request(page, 'logout', 'POST')
    await login(page, data.users.manager)

    for (const payload of [{ ...proposal, code: 'mapping.history.view' }, { ...proposal, contexts: [{ entity_kind: 'Main Portal' }] }, { ...proposal, context_changes: [] }]) {
      expect((await request(page, 'authorization/permissions/mapping.initiate', 'PUT', payload)).status).toBe(422)
      expect(fixture('state', { code: 'mapping.initiate' })).toEqual(before)
    }

    expect((await request(page, 'authorization/permissions/mapping.initiate', 'PUT', { ...proposal, expected_version: before.definition.version - 1 })).status).toBe(409)
    expect(fixture('state', { code: 'mapping.initiate' })).toEqual(before)
  })
})
