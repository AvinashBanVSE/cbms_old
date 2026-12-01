import { execFileSync } from 'node:child_process'

import { expect, test, type Page } from '@playwright/test'

test.setTimeout(180_000)
test.describe.configure({ mode: 'serial' })

type Identity = { id: string; code: string; email: string }
type Fixture = {
  shop: string
  distributor: string
  sibling: string
  users: Record<'shop' | 'distributor' | 'sibling', Identity>
}
type ApiResponse = { status: number; body: any }

const password = 'Auth25-Mapping-Password-879!'

function fixture(command: string, input: object = {}) {
  return JSON.parse(execFileSync('php', ['e2e/mapping-fixture.php', command, JSON.stringify(input)], {
    env: {
      ...process.env,
      APP_ENV: process.env.APP_ENV ?? 'testing',
      APP_KEY: process.env.APP_KEY ?? 'base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=',
      CACHE_STORE: process.env.CACHE_STORE ?? 'database',
      DB_CONNECTION: process.env.DB_CONNECTION ?? 'pgsql',
      DB_HOST: process.env.DB_HOST ?? '127.0.0.1',
      DB_PORT: process.env.DB_PORT ?? '5432',
      DB_DATABASE: process.env.DB_DATABASE ?? 'cbms_group_eb_fresh',
      DB_USERNAME: process.env.DB_USERNAME ?? 'cbmstest',
      DB_PASSWORD: process.env.DB_PASSWORD ?? 'cbmstest',
      LOG_LEVEL: process.env.LOG_LEVEL ?? 'debug',
      LOG_JSON: process.env.LOG_JSON ?? 'false',
    },
    encoding: 'utf8',
  }))
}

async function browserRequest(page: Page, path: string, method = 'GET', data?: object): Promise<ApiResponse> {
  return page.evaluate(async ({ path, method, data }) => {
    const csrf = await fetch('/api/v1/csrf')
    const token = (await csrf.json()).token as string

    const response = await fetch(`/api/v1/${path}`, {
      method,
      headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': token },
      body: data === undefined ? undefined : JSON.stringify(data),
    })

    return { status: response.status, body: await response.json().catch(() => null) }
  }, { path, method, data })
}

async function login(page: Page, identity: Identity) {
  await page.goto('/pages/auth/login-v3')
  await page.getByLabel('User Code*').fill(identity.code)
  await page.getByLabel('Email, Username or Mobile Number*').fill(identity.email)
  await page.getByLabel('Password*').fill(password)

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

async function logout(page: Page) {
  const response = await browserRequest(page, 'logout', 'POST')

  expect(response.status).toBe(204)
}

async function switchUser(page: Page, identity: Identity) {
  await logout(page)
  await login(page, identity)
}

test.describe('AUTH-25 Distributor-Shop mapping lifecycle', () => {
  let data: Fixture

  test.beforeAll(() => {
    data = fixture('create') as Fixture
  })

  test('uses the real login UI and isolates mapping contexts from a sibling distributor', async ({ page }) => {
    await login(page, data.users.shop)

    const contexts = await browserRequest(page, 'mapping-contexts')

    expect(contexts.status).toBe(200)
    expect(contexts.body).toEqual(expect.arrayContaining([
      expect.objectContaining({ id: data.shop, kind: 'Shop' }),
    ]))
    expect(contexts.body).not.toEqual(expect.arrayContaining([
      expect.objectContaining({ id: data.distributor }),
      expect.objectContaining({ id: data.sibling }),
    ]))

    await switchUser(page, data.users.sibling)
    const siblingContexts = await browserRequest(page, 'mapping-contexts')

    expect(siblingContexts.status).toBe(200)
    expect(siblingContexts.body).toEqual(expect.arrayContaining([
      expect.objectContaining({ id: data.sibling, kind: 'Distributor' }),
    ]))
    expect(siblingContexts.body).not.toEqual(expect.arrayContaining([
      expect.objectContaining({ id: data.shop }),
      expect.objectContaining({ id: data.distributor }),
    ]))
  })

  test('supports recipient rejection and initiator withdrawal, each allowing a fresh request', async ({ page }) => {
    await login(page, data.users.shop)
    const first = await browserRequest(page, `shops/${data.shop}/mappings`, 'POST', { distributor_id: data.distributor })

    expect(first.status).toBe(201)
    expect(first.body).toMatchObject({ id: expect.any(String), code: expect.stringMatching(/^[a-f0-9]{32}$/) })
    const rejectedId = first.body.id as string

    await switchUser(page, data.users.distributor)
    const reject = await browserRequest(page, `businesses/${data.distributor}/mappings/${rejectedId}/reject`, 'POST')

    expect(reject.status).toBe(200)
    expect(reject.body).toMatchObject({ id: rejectedId, state: 'Rejected' })

    await switchUser(page, data.users.shop)
    const second = await browserRequest(page, `shops/${data.shop}/mappings`, 'POST', { distributor_id: data.distributor })

    expect(second.status).toBe(201)
    const withdrawnId = second.body.id as string

    await switchUser(page, data.users.distributor)
    const wrongWithdrawal = await browserRequest(page, `businesses/${data.distributor}/mappings/${withdrawnId}/withdraw`, 'POST')

    expect(wrongWithdrawal.status).toBe(403)

    await switchUser(page, data.users.shop)
    const withdraw = await browserRequest(page, `businesses/${data.shop}/mappings/${withdrawnId}/withdraw`, 'POST')

    expect(withdraw.status).toBe(200)
    expect(withdraw.body).toMatchObject({ id: withdrawnId, state: 'Withdrawn' })

    const state = fixture('state', { fixture: { mapping: withdrawnId } })

    expect(state.mapping.state).toBe('Withdrawn')
    expect(state.history.map((entry: { action: string }) => entry.action)).toEqual(['withdrawn', 'initiated'])
    expect(state.events.map((entry: { action: string }) => entry.action)).toEqual(['mapping.initiated', 'mapping.withdrawn'])
  })

  test('verifies, confirms, terminates, exposes safe history, and denies sibling access', async ({ page }) => {
    await login(page, data.users.shop)
    const start = await browserRequest(page, `shops/${data.shop}/mappings`, 'POST', { distributor_id: data.distributor })

    expect(start.status).toBe(201)
    const mappingId = start.body.id as string
    const firstCode = start.body.code as string

    await switchUser(page, data.users.sibling)
    const siblingVerify = await browserRequest(page, `distributors/${data.sibling}/mappings/verify`, 'POST', { shop_id: data.shop, code: firstCode })

    expect(siblingVerify.status).toBe(422)
    const siblingHistory = await browserRequest(page, `businesses/${data.sibling}/mappings/${mappingId}/history`)

    expect(siblingHistory.status).toBe(403)

    await switchUser(page, data.users.distributor)
    const verify = await browserRequest(page, `distributors/${data.distributor}/mappings/${mappingId}/verify`, 'POST', { shop_id: data.shop, code: firstCode })

    expect(verify.status).toBe(200)
    expect(verify.body).toMatchObject({ id: mappingId, code: expect.stringMatching(/^[a-f0-9]{32}$/) })
    const secondCode = verify.body.code as string

    await switchUser(page, data.users.shop)
    const confirm = await browserRequest(page, `shops/${data.shop}/mappings/${mappingId}/confirm`, 'POST', { distributor_id: data.distributor, code: secondCode })

    expect(confirm.status).toBe(200)
    expect(confirm.body).toEqual({ id: mappingId, state: 'Active' })
    expect((await browserRequest(page, `shops/${data.shop}/mappings/${mappingId}/confirm`, 'POST', { distributor_id: data.distributor, code: secondCode })).status).toBe(422)

    const end = await browserRequest(page, `businesses/${data.shop}/mappings/${mappingId}/end`, 'POST')

    expect(end.status).toBe(200)
    expect(end.body).toEqual({ id: mappingId, state: 'Terminated' })

    const history = await browserRequest(page, `businesses/${data.shop}/mappings/${mappingId}/history`)

    expect(history.status).toBe(200)
    expect(history.body.mapping_type).toMatchObject({ code: 'distributor_shop', allowed_transactions: [], shared_data_fields: [] })
    expect(history.body.data).toHaveLength(4)
    expect(history.body.data.map((entry: { action: string }) => entry.action)).toEqual(['terminated', 'activated', 'distributor_code_verified', 'initiated'])

    for (const entry of history.body.data) {
      expect(entry).not.toHaveProperty('actor_id')
      expect(entry).not.toHaveProperty('code_digest')
    }

    const state = fixture('state', { fixture: { mapping: mappingId } })

    expect(state.mapping).toMatchObject({ id: mappingId, shop_id: data.shop, distributor_id: data.distributor, state: 'Terminated', code_digest: null })
    expect(state.history).toHaveLength(4)
    expect(state.events.map((entry: { action: string }) => entry.action)).toEqual([
      'mapping.initiated', 'mapping.distributor_code_verified', 'mapping.activated', 'mapping.terminated', 'mapping.history_viewed',
    ])
  })
})
