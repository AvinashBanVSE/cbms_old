import { execFileSync } from 'node:child_process'

import { expect, test, type Page } from '@playwright/test'

type Identity = { id: string; code: string; email: string }
type Fixture = { business: string; other: string; role: string; users: Record<string, Identity> }

function fixture(command: string, input: object = {}) {
  return JSON.parse(execFileSync('php', ['e2e/notification-fixture.php', command, JSON.stringify(input)], {
    env: { ...process.env, APP_ENV: 'testing', APP_KEY: 'base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=', DB_CONNECTION: 'pgsql', DB_HOST: '127.0.0.1', DB_PORT: '5432', DB_DATABASE: 'cbms_group_eb_fresh', DB_USERNAME: 'cbmstest', DB_PASSWORD: 'cbmstest', LOG_LEVEL: 'debug', LOG_JSON: 'false' },
    encoding: 'utf8',
  }))
}

async function request(page: Page, path: string, method = 'GET', data?: object) {
  return page.evaluate(async ({ path, method, data }) => {
    const token = await (await fetch('/api/v1/csrf')).json()
    const response = await fetch(`/api/v1/${path}`, { method, headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': token.token }, body: data === undefined ? undefined : JSON.stringify(data) })

    return { status: response.status, body: await response.json().catch(() => null) }
  }, { path, method, data })
}

async function login(page: Page, identity: Identity) {
  await page.goto('/pages/auth/login-v3')
  await page.getByLabel('User Code*').fill(identity.code)
  await page.getByLabel('Email, Username or Mobile Number*').fill(identity.email)
  await page.getByLabel('Password*').fill('Auth25-Notification-Password-879!')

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

test.describe('AUTH-25 notification delivery and history', () => {
  let data: Fixture

  test.beforeAll(() => { data = fixture('create') })

  test('configures exact-entity user and role recipients through the existing UI', async ({ page }) => {
    await login(page, data.users.manager)
    await page.goto('/apps/roles')
    const settings = page.locator('[data-slot="card"]').filter({ hasText: 'Notification settings' })

    await settings.getByRole('combobox', { name: 'Business entity' }).selectOption(data.business)
    await settings.getByRole('combobox', { name: 'Notification event' }).selectOption('role.changed')
    await settings.getByLabel('Enable notification').check()
    await settings.getByLabel(data.users.recipient.code, { exact: true }).check()
    await settings.getByLabel('AUTH25 Notification recipients', { exact: true }).check()
    const saved = page.waitForResponse(response => response.url().endsWith(`/notifications/role.changed`) && response.request().method() === 'PUT')

    await settings.getByRole('button', { name: 'Save notification settings' }).click()
    expect((await saved).status()).toBe(200)
    const state = fixture('state', { business: data.business })

    expect(state.policies).toHaveLength(1)
    expect(JSON.parse(state.policies[0].user_ids)).toEqual([data.users.recipient.id])
    expect(JSON.parse(state.policies[0].role_ids)).toEqual([data.role])
    expect(state.policies[0].enabled).toBe(true)
  })

  test('rejects unauthorized settings, foreign recipients, unsupported channels and stale versions without side effects', async ({ page }) => {
    await login(page, data.users.outsider)
    const base = `entities/${data.business}/notifications`
    const input = { enabled: true, channel: 'email', expected_version: 1, user_ids: [data.users.recipient.id], role_ids: [] }

    expect((await request(page, `${base}/role.changed`, 'PUT', input)).status).toBe(403)
    expect((await request(page, `${base}/deliveries`)).status).toBe(403)
    await request(page, 'logout', 'POST')
    await login(page, data.users.manager)
    expect((await request(page, `${base}/role.changed`, 'PUT', { ...input, user_ids: [data.users.outsider.id] })).status).toBe(422)
    expect((await request(page, `${base}/role.changed`, 'PUT', { ...input, channel: 'sms' })).status).toBe(422)
    expect((await request(page, `${base}/role.changed`, 'PUT', { ...input, expected_version: 0 })).status).toBe(409)
    expect(fixture('state', { business: data.business }).policies[0].version).toBe(1)
    expect(fixture('state', { business: data.business }).deliveries).toHaveLength(0)
  })

  test('real role writer produces deduplicated safe email and browser-visible delivery history', async ({ page }) => {
    await login(page, data.users.manager)
    const created = await request(page, `entities/${data.business}/roles`, 'POST', { name: 'AUTH25 Notification producer', actions: [], grant_actions: [] })

    expect(created.status).toBe(201)
    let state = fixture('state', { business: data.business })

    expect(state.roles.some((role: { id: string }) => role.id === created.body.id)).toBe(true)
    expect(state.deliveries).toHaveLength(1)
    expect(state.deliveries[0]).toMatchObject({ status: 'pending', recipient_id: data.users.recipient.id, event: 'role.changed' })
    fixture('duplicate-event', { business: data.business, event: state.deliveries[0].event_id })
    expect(fixture('state', { business: data.business }).deliveries).toHaveLength(1)
    const delivered = fixture('deliver')
    const messages = delivered.messages.filter((message: { to: string }) => message.to === data.users.recipient.email)

    expect(messages).toHaveLength(1)
    expect(messages[0].body).toContain('Role definition changed')
    for (const sensitive of ['://', data.users.recipient.code, data.users.recipient.id, data.business]) expect(messages[0].body).not.toContain(sensitive)
    expect(fixture('deliver').messages).toHaveLength(0)
    state = fixture('state', { business: data.business })
    expect(state.deliveries[0].status).toBe('sent')
    const history = await request(page, `entities/${data.business}/notifications/deliveries`)

    expect(history.status).toBe(200)
    expect(history.body.data).toHaveLength(1)
    expect(history.body.data[0]).toMatchObject({ status: 'sent', event: 'role.changed' })
    expect(history.body.data[0]).not.toHaveProperty('recipient_id')
    await page.goto('/apps/roles')
    const settings = page.locator('[data-slot="card"]').filter({ hasText: 'Notification settings' })

    await settings.getByRole('combobox', { name: 'Business entity' }).selectOption(data.business)
    await expect(settings.getByText(/Role definition changed · sent/)).toBeVisible()
    expect(fixture('state', { business: data.other }).deliveries).toHaveLength(0)
  })


  test('failed approved-delivery guard is recorded and never automatically replayed', async ({ page }) => {
    await login(page, data.users.manager)
    expect((await request(page, `entities/${data.business}/roles`, 'POST', { name: 'AUTH25 Failed producer', actions: [], grant_actions: [] })).status).toBe(201)
    fixture('fail-delivery')
    const state = fixture('state', { business: data.business })

    expect(state.deliveries.filter((row: { status: string }) => row.status === 'failed')).toHaveLength(1)
    expect(fixture('deliver').messages).toHaveLength(0)
    const history = await request(page, `entities/${data.business}/notifications/deliveries`)

    expect(history.body.data.some((row: { status: string }) => row.status === 'failed')).toBe(true)
  })

  test('delivery revalidates recipient scope and cancels without sending', async ({ page }) => {
    await login(page, data.users.manager)
    expect((await request(page, `entities/${data.business}/roles`, 'POST', { name: 'AUTH25 Cancelled producer', actions: [], grant_actions: [] })).status).toBe(201)
    fixture('remove-recipient-scope', { business: data.business, user: data.users.recipient.id })
    expect(fixture('deliver').messages).toHaveLength(0)
    const state = fixture('state', { business: data.business })

    expect(state.deliveries.map((row: { status: string }) => row.status).sort()).toEqual(['cancelled', 'failed', 'sent'])
    const history = await request(page, `entities/${data.business}/notifications/deliveries`)

    expect(history.body.data.some((row: { status: string }) => row.status === 'cancelled')).toBe(true)
  })
})
