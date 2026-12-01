import { execFileSync } from 'node:child_process'

import { expect, test, type Page, type Locator } from '@playwright/test'

type Identity = { id: string; code: string; email: string }
type Fixture = { portal: string; organization: string; business: string; sibling: string; label: string; tenant: string; role: string; roleName: string; records: string[]; users: Record<string, Identity> }
type Row = Record<string, any>

function fixture(command: string, input: object = {}): any {
  return JSON.parse(execFileSync('php', ['e2e/authority-fixture.php', command, JSON.stringify(input)], {
    env: {
      ...process.env,
      APP_ENV: process.env.APP_ENV ?? 'testing',
      APP_KEY: process.env.APP_KEY ?? 'base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=',
      DB_CONNECTION: process.env.DB_CONNECTION ?? 'pgsql',
      DB_HOST: process.env.DB_HOST ?? '127.0.0.1',
      DB_PORT: process.env.DB_PORT ?? '5432',
      DB_DATABASE: process.env.DB_DATABASE ?? 'cbms_group_eb_fresh',
      DB_USERNAME: process.env.DB_USERNAME ?? 'cbmstest',
      DB_PASSWORD: process.env.DB_PASSWORD ?? 'cbmstest',
      CACHE_STORE: process.env.CACHE_STORE ?? 'database',
      LOG_LEVEL: process.env.LOG_LEVEL ?? 'debug',
      LOG_JSON: process.env.LOG_JSON ?? 'false',
      BCRYPT_ROUNDS: process.env.BCRYPT_ROUNDS ?? '4',
    },
    encoding: 'utf8',
  }))
}

const state = (f: Fixture): Record<string, Row[]> => fixture('state', { fixture: f })
const mutate = (f: Fixture, mutation: string) => fixture('mutate', { fixture: f, mutation })
const roles = (f: Fixture) => `entities/${f.business}/roles`
const decision = (f: Fixture, id: string) => `${roles(f)}/approvals/${id}/decision`
const history = (f: Fixture, index = 0) => `businesses/${f.business}/mappings/${f.records[index]}/history`

// Real browser requests cover absent authoring forms and adversarial submissions, never mocked routes.
async function api(page: Page, path: string, method = 'GET', data?: object) {
  return page.evaluate(async ({ path, method, data }) => {
    const headers: Record<string, string> = { Accept: 'application/json' }

    if (method !== 'GET') {
      const csrf = await (await fetch('/api/v1/csrf', { credentials: 'include' })).json()

      headers['X-CSRF-TOKEN'] = csrf.token
      headers['Content-Type'] = 'application/json'
    }

    const response = await fetch(`/api/v1/${path}`, { method, credentials: 'include', headers, body: data === undefined ? undefined : JSON.stringify(data) })

    return { status: response.status, body: await response.json().catch(() => null) }
  }, { path, method, data })
}

async function login(page: Page, identity: Identity) {
  await page.goto('/pages/auth/login-v3')
  await page.getByLabel('User Code*').fill(identity.code)
  await page.getByLabel('Email, Username or Mobile Number*').fill(identity.email)
  await page.getByLabel('Password*').fill('Auth25-Authority-Password-879!')

  for (;;) {
    const pending = page.waitForResponse(r => r.url().endsWith('/api/v1/login') && r.request().method() === 'POST')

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

async function entity(page: Page, container: Page | Locator, f: Fixture, id = f.business) {
  const input = container.getByPlaceholder('Search business name').first()
  const select = container.getByRole('combobox', { name: 'Business entity', exact: true }).first()

  const targetSearch = encodeURIComponent(f.label)

  for (let attempt = 0; attempt < 3; attempt++) {
    const discovery = page.waitForResponse(response => response.url().includes(`search=${targetSearch}`) && response.request().method() === 'GET')

    await input.fill(f.label)
    await discovery

    if (await select.locator(`option[value="${id}"]`).count() === 1) {
      await select.selectOption(id)

      return
    }
  }

  await expect(select.locator(`option[value="${id}"]`)).toHaveCount(1)
  await select.selectOption(id)
}

async function response(page: Page, path: string, method: string, action: () => Promise<unknown>, status = 200) {
  const pending = page.waitForResponse(r => new URL(r.url()).pathname === `/api/v1/${path}` && r.request().method() === method)

  await action()
  const result = await pending
  const body = await result.json()

  expect(result.status(), JSON.stringify(body)).toBe(status)

  return body
}

async function editor(page: Page, f: Fixture) {
  await page.goto('/apps/roles')
  const card = page.locator('[data-slot="card"]').filter({ has: page.getByText('Entity roles', { exact: true }) })

  await entity(page, card, f)
  await card.getByRole('button', { name: f.roleName, exact: true }).click()

  return card
}

async function assign(page: Page, f: Fixture) {
  const card = await editor(page, f)

  await card.getByLabel('User code', { exact: true }).fill(f.users.target.code)
  const change = await response(page, `${roles(f)}/${f.role}/assign`, 'POST', () => card.getByRole('button', { name: 'Assign', exact: true }).click(), 202)

  expect(change.status).toBe('pending')
  expect(state(f).organization_role_assignments).toHaveLength(0)

  return change.id as string
}

async function roleVote(page: Page, f: Fixture, id: string, expected: string) {
  await page.goto('/apps/role-approvals')
  await entity(page, page, f)
  const row = page.locator('div.rounded.border.p-3').filter({ has: page.getByRole('heading', { name: new RegExp(f.roleName) }) })
  const result = await response(page, decision(f, id), 'POST', () => row.getByRole('button', { name: 'Approve', exact: true }).click())

  expect(result.status).toBe(expected)
  await expect(page.getByRole('status')).toContainText(expected === 'pending' ? 'Vote recorded' : `Request ${expected}`)
}

async function deny(page: Page, f: Fixture) {
  const result = await api(page, `${roles(f)}/denies`, 'POST', { user_id: f.users.target.id, action: 'mapping.history.view', reason: 'Acceptance restriction' })

  expect(result.status, JSON.stringify(result.body)).toBe(201)
  expect(state(f).entity_permission_denies).toHaveLength(1)

  return result.body.id as string
}

async function restrictVote(page: Page, f: Fixture, id: string, reason: string) {
  await page.goto('/apps/restriction-approvals')
  await entity(page, page, f)
  const row = page.locator('section').filter({ has: page.getByText(reason, { exact: true }) })
  const result = await response(page, `${roles(f)}/restrictions/approvals/${id}/decision`, 'POST', () => row.getByRole('button', { name: 'Approve', exact: true }).click())

  expect(result.status).toBe('approved')
  await expect(page.getByRole('status')).toContainText('Request approved')
}

async function clearancePanel(page: Page, f: Fixture, source = 'user') {
  await page.goto('/apps/clearances')
  await page.getByLabel('Clearance source').selectOption(source)
  await entity(page, page, f)
}

async function clearanceRequest(page: Page, f: Fixture, source = 'user') {
  await clearancePanel(page, f, source)
  const form = page.locator('form').filter({ has: page.getByRole('heading', { name: 'Request Sensitive clearance', exact: true }) })
  const target = source === 'user' ? f.users.target.id : f.role

  await form.getByRole('textbox', { name: source === 'user' ? 'Find user code' : 'Find role name' }).fill(source === 'user' ? f.users.target.code : f.roleName)
  await expect(form.getByLabel('Eligible target').locator(`option[value="${target}"]`)).toHaveCount(1)
  await form.getByLabel('Eligible target').selectOption(target)
  await form.getByLabel('Reason', { exact: true }).fill(`Sensitive ${source} acceptance`)
  const path = `entities/${f.business}/clearances${source === 'role' ? '/role' : ''}`
  const result = await response(page, `${path}/requests`, 'POST', () => form.getByRole('button', { name: 'Request clearance', exact: true }).click(), 202)

  expect(result.status).toBe('pending')
  expect(state(f)[source === 'user' ? 'user_clearance_grants' : 'role_clearance_grants']).toHaveLength(0)

  return { id: result.id as string, path }
}

async function clearanceVote(page: Page, f: Fixture, change: { id: string; path: string }, source: string, expected: string) {
  await clearancePanel(page, f, source)
  const queue = page.locator('section').filter({ has: page.getByRole('heading', { name: 'Clearance approval requests', exact: true }) })
  const result = await response(page, `${change.path}/approvals/${change.id}/decision`, 'POST', () => queue.getByRole('button', { name: 'Approve', exact: true }).click())

  expect(result.status).toBe(expected)
  await expect(page.getByRole('status')).toContainText(`Request ${expected}`)
}

test.describe('AUTH-25 authority browser acceptance', () => {
  test.setTimeout(180_000)
  test('role assignment enforces two-person quorum, unauthorized absent effects and replay protection', async ({ page }) => {
    const f: Fixture = fixture('create')

    await login(page, f.users.manager)
    const id = await assign(page, f)

    expect((await api(page, decision(f, id), 'POST', { decision: 'approve' })).status).toBe(403)
    await login(page, f.users.target)
    expect((await api(page, decision(f, id), 'POST', { decision: 'approve' })).status).toBe(403)
    expect((await api(page, history(f))).status).toBe(403)
    await login(page, f.users.outsider)
    expect((await api(page, decision(f, id), 'POST', { decision: 'approve' })).status).toBe(403)
    expect(state(f).entity_role_votes).toHaveLength(0)
    await login(page, f.users.reviewer)
    await roleVote(page, f, id, 'pending')
    expect(state(f).organization_role_assignments).toHaveLength(0)
    expect((await api(page, decision(f, id), 'POST', { decision: 'approve' })).status).toBe(409)
    await login(page, f.users.second)
    await roleVote(page, f, id, 'approved')
    expect(state(f).organization_role_assignments).toEqual([expect.objectContaining({ user_id: f.users.target.id, role_id: f.role })])
    expect(state(f).entity_role_votes).toHaveLength(2)
    expect((await api(page, decision(f, id), 'POST', { decision: 'approve' })).status).toBe(409)
    await login(page, f.users.target)
    expect((await api(page, history(f))).status).toBe(200)
  })
  test('assigned-role edit and grant-limit expansion stay frozen until exact edit approval', async ({ page }) => {
    const f: Fixture = fixture('create', { assigned: true })

    await login(page, f.users.manager)
    const card = await editor(page, f)
    const form = card.locator('form')
    const catalogue = await api(page, `${roles(f)}/catalogue`)

    expect(catalogue.status).toBe(200)
    await form.getByLabel('Role name', { exact: true }).fill(`${f.roleName} edited`)
    const permission = form.locator('div.rounded.border.p-2').filter({ hasText: catalogue.body.labels['mapping.confirm'] })

    await permission.getByRole('checkbox').first().check()
    await permission.getByLabel('May grant', { exact: true }).check()
    const change = await response(page, `${roles(f)}/${f.role}`, 'PUT', () => form.getByRole('button', { name: 'Save role', exact: true }).click(), 202)

    expect(state(f).organization_role_permissions.map(r => r.action)).toEqual(['mapping.history.view'])
    expect(state(f).entity_role_grant_limits).toHaveLength(0)
    expect((await api(page, decision(f, change.id), 'POST', { decision: 'approve' })).status).toBe(403)
    await login(page, f.users.reviewer)
    await roleVote(page, f, change.id, 'approved')
    expect(state(f).organization_business_roles[0]).toMatchObject({ name: `${f.roleName} edited`, version: 2 })
    expect(state(f).organization_role_permissions.map(r => r.action)).toContain('mapping.confirm')
    expect(state(f).entity_role_grant_limits).toEqual([expect.objectContaining({ action: 'mapping.confirm' })])
  })
  test('ordinary revocation preserves pending access then removes only approved assignment', async ({ page }) => {
    const f: Fixture = fixture('create', { assigned: true })

    await login(page, f.users.manager)
    const card = await editor(page, f)

    await card.getByLabel('User code', { exact: true }).fill(f.users.target.code)
    await card.getByLabel('Revocation reason').fill('Reviewed ordinary revocation')
    const change = await response(page, `${roles(f)}/${f.role}/revoke`, 'POST', () => card.getByRole('button', { name: 'Revoke assignment', exact: true }).click(), 202)

    expect(state(f).organization_role_assignments).toHaveLength(1)
    await login(page, f.users.target)
    expect((await api(page, history(f))).status).toBe(200)
    await login(page, f.users.reviewer)
    await roleVote(page, f, change.id, 'approved')
    expect(state(f).organization_role_assignments).toHaveLength(0)
    expect(state(f).organization_role_permissions).toHaveLength(1)
    await login(page, f.users.target)
    expect((await api(page, history(f))).status).toBe(403)
  })
  test('Direct Deny blocks retained role immediately; approved removal restores access and rejects replay', async ({ page }) => {
    const f: Fixture = fixture('create', { assigned: true })

    await login(page, f.users.manager)
    const denyId = await deny(page, f)
    const reason = 'Reviewed deny removal'
    const change = await api(page, `${roles(f)}/denies/${denyId}`, 'DELETE', { reason })

    expect(change.status).toBe(202)
    expect(state(f).entity_permission_denies).toHaveLength(1)
    expect((await api(page, `${roles(f)}/restrictions/approvals/${change.body.id}/decision`, 'POST', { decision: 'approve' })).status).toBe(403)
    await login(page, f.users.target)
    expect((await api(page, history(f))).status).toBe(403)
    expect(state(f).organization_role_assignments).toHaveLength(1)
    await login(page, f.users.reviewer)
    await restrictVote(page, f, change.body.id, reason)
    expect(state(f).entity_permission_denies).toHaveLength(0)
    expect((await api(page, `${roles(f)}/restrictions/approvals/${change.body.id}/decision`, 'POST', { decision: 'approve' })).status).toBe(409)
    await login(page, f.users.target)
    expect((await api(page, history(f))).status).toBe(200)
  })
  test('Direct Deny expiry remains unset until independent approval', async ({ page }) => {
    const f: Fixture = fixture('create', { assigned: true })

    await login(page, f.users.manager)
    const denyId = await deny(page, f)
    const reason = 'Reviewed deny expiry'
    const expiry = new Date(Date.now() + 3600_000).toISOString()
    const change = await api(page, `${roles(f)}/denies/${denyId}/expiry`, 'POST', { reason, expires_at: expiry })

    expect(change.status, JSON.stringify(change.body)).toBe(202)
    expect(state(f).entity_permission_denies[0].expires_at).toBeNull()
    await login(page, f.users.reviewer)
    await restrictVote(page, f, change.body.id, reason)
    expect(Math.abs(Date.parse(state(f).entity_permission_denies[0].expires_at) - Date.parse(expiry))).toBeLessThan(1000)
    await login(page, f.users.target)
    expect((await api(page, history(f))).status).toBe(403)
  })
  test('approved record exception waives only Record A; immediate revocation restores deny', async ({ page }) => {
    const f: Fixture = fixture('create', { assigned: true })

    await login(page, f.users.manager)
    await deny(page, f)
    const reason = 'Record A only waiver'
    const change = await api(page, `${roles(f)}/denies/exceptions`, 'POST', { user_id: f.users.target.id, action: 'mapping.history.view', scope: 'record', target_id: f.records[0], expected_version: 0, reason })

    expect(change.status, JSON.stringify(change.body)).toBe(202)
    expect(state(f).entity_deny_exceptions).toHaveLength(0)
    await login(page, f.users.target)
    expect((await api(page, history(f))).status).toBe(403)
    await login(page, f.users.reviewer)
    await restrictVote(page, f, change.body.id, reason)
    expect(state(f).entity_deny_exceptions).toEqual([expect.objectContaining({ target_id: f.records[0], scope: 'record', active: true })])
    await login(page, f.users.target)
    expect((await api(page, history(f))).status).toBe(200)
    expect((await api(page, history(f, 1))).status).toBe(403)
    const context = await api(page, 'authorization-context')

    expect(context.status).toBe(200)
    expect(context.body.decisions.find((d: Row) => d.business_id === f.business).allowed).not.toContain('mapping.history.view')
    const exceptionId = state(f).entity_deny_exceptions[0].id

    expect((await api(page, `${roles(f)}/denies/exceptions/${exceptionId}`, 'DELETE', { reason: 'Unauthorized self revocation' })).status).toBe(403)
    await login(page, f.users.manager)
    expect((await api(page, `${roles(f)}/denies/exceptions/${exceptionId}`, 'DELETE', { reason: 'End waiver' })).status).toBe(200)
    expect(state(f).entity_deny_exceptions[0].active).toBe(false)
    await login(page, f.users.target)
    expect((await api(page, history(f))).status).toBe(403)
  })
  test('scope expansion requires approval, grants no permissions and exclusion restricts immediately', async ({ page }) => {
    const f: Fixture = fixture('create')

    await login(page, f.users.manager)
    await page.goto('/apps/scopes')
    await page.getByRole('textbox', { name: 'User code', exact: true }).fill(f.users.target.code)
    await page.getByRole('button', { name: 'Load user', exact: true }).click()
    await expect(page.getByText(`User ${f.users.target.code} · Profile version 0`, { exact: true })).toBeVisible()
    await page.getByLabel('Scope selector').selectOption('selected')
    const sibling = page.locator('div.rounded.border.p-2').filter({ hasText: `${f.label} Distributor` })

    await sibling.getByLabel('Include', { exact: true }).check()
    await page.getByLabel('Reason', { exact: true }).fill('Include eligible sibling')
    const change = await response(page, `authorization/scopes/users/${f.users.target.code}/changes`, 'POST', () => page.getByRole('button', { name: 'Request scope change', exact: true }).click(), 202)

    expect(state(f).authorization_scope_profiles).toHaveLength(0)
    expect(state(f).customer_business_scopes.map(r => r.business_id)).not.toContain(f.sibling)
    await login(page, f.users.reviewer)
    await page.goto('/apps/scopes')
    await entity(page, page, f, f.organization)
    const result = await response(page, `authorization/scopes/entities/${f.organization}/approvals/${change.id}`, 'POST', () => page.getByRole('button', { name: 'Approve', exact: true }).click())

    expect(result.status).toBe('approved')
    expect(state(f).authorization_scope_profiles[0]).toMatchObject({ selector: 'selected', version: 1 })
    expect(state(f).customer_business_scopes.map(r => r.business_id)).toContain(f.sibling)
    expect(state(f).customer_permissions).toHaveLength(0)
    await login(page, f.users.target)
    expect((await api(page, 'authorization-context')).body.decisions.find((d: Row) => d.business_id === f.sibling).allowed).toEqual([])
    await login(page, f.users.manager)
    await page.goto('/apps/scopes')
    await page.getByRole('textbox', { name: 'User code', exact: true }).fill(f.users.target.code)
    await page.getByRole('button', { name: 'Load user', exact: true }).click()
    await expect(page.getByText(`User ${f.users.target.code} · Profile version 1`, { exact: true })).toBeVisible()
    await page.getByLabel('Reason', { exact: true }).fill('Immediate sibling restriction')
    await response(page, `authorization/scopes/users/${f.users.target.code}/exclude`, 'POST', () => sibling.getByRole('button', { name: 'Exclude immediately', exact: true }).click())
    expect(state(f).authorization_scope_exclusions).toEqual([expect.objectContaining({ business_id: f.sibling })])
    await login(page, f.users.target)
    expect((await api(page, 'authorization-context')).body.decisions.some((d: Row) => d.business_id === f.sibling)).toBe(false)
  })

  for (const source of ['user', 'role']) {
    test(`${source} Sensitive clearance requires independent approval and exact-source revocation`, async ({ page }) => {
      const f: Fixture = fixture('create', { assigned: true })

      await login(page, f.users.clearer)
      const change = await clearanceRequest(page, f, source)

      expect((await api(page, `${change.path}/approvals/${change.id}/decision`, 'POST', { decision: 'approve' })).status).toBe(403)
      await login(page, f.users.target)
      expect((await api(page, 'authorization-context')).body.decisions.find((d: Row) => d.business_id === f.business).clearance).toBe('normal')
      await login(page, f.users.clearReviewer)
      await clearanceVote(page, f, change, source, 'approved')
      const table = source === 'user' ? 'user_clearance_grants' : 'role_clearance_grants'

      expect(state(f)[table]).toHaveLength(1)
      expect(state(f).customer_permissions).toHaveLength(0)
      expect((await api(page, `${change.path}/approvals/${change.id}/decision`, 'POST', { decision: 'approve' })).status).toBe(409)
      await login(page, f.users.target)
      const context = await api(page, 'authorization-context')

      expect(context.body.decisions.find((d: Row) => d.business_id === f.business).clearance).toBe('sensitive')
      expect(context.body.decisions.find((d: Row) => d.business_id === f.organization).clearance).toBe('normal')
      expect((await api(page, `entities/${f.business}/clearances/${source}/${state(f)[table][0].id}`, 'DELETE', { reason: 'Unauthorized self revocation' })).status).toBe(403)
      await login(page, f.users.clearer)
      await clearancePanel(page, f, source)
      await page.getByRole('button', { name: 'Revoke grant', exact: true }).click()
      await page.getByRole('textbox', { name: 'Revocation reason', exact: true }).fill('Remove exact source elevation')
      await response(page, `entities/${f.business}/clearances/${source}/${state(f)[table][0].id}`, 'DELETE', () => page.getByRole('button', { name: 'Confirm revocation', exact: true }).click())
      expect(state(f)[table]).toHaveLength(0)
      expect(state(f).organization_role_assignments).toHaveLength(1)
      await login(page, f.users.target)
      expect((await api(page, 'authorization-context')).body.decisions.find((d: Row) => d.business_id === f.business).clearance).toBe('normal')
    })
  }

  for (const mutation of ['request', 'requester-authority', 'policy', 'beneficiary-scope', 'recorded-reviewer-permission']) {
    test(`stale ${mutation} invalidates assignment at final execution without grant`, async ({ page }) => {
      const f: Fixture = fixture('create')

      await login(page, f.users.manager)
      const id = await assign(page, f)

      await login(page, f.users.reviewer)
      await roleVote(page, f, id, 'pending')
      mutate(f, mutation)
      await login(page, f.users.second)
      await roleVote(page, f, id, 'invalidated')
      expect(state(f).entity_role_changes.find(r => r.id === id)?.status).toBe('invalidated')
      expect(state(f).organization_role_assignments).toHaveLength(0)
      expect((await api(page, decision(f, id), 'POST', { decision: 'approve' })).status).toBe(409)
      await login(page, f.users.target)
      expect((await api(page, history(f))).status).toBe(403)
    })
  }

  test('stale current reviewer cannot cast final vote or retain inbox eligibility', async ({ page }) => {
    const f: Fixture = fixture('create')

    await login(page, f.users.manager)
    const id = await assign(page, f)

    await login(page, f.users.reviewer)
    await roleVote(page, f, id, 'pending')
    await login(page, f.users.second)
    await page.goto('/apps/role-approvals')
    await entity(page, page, f)
    await expect(page.getByRole('button', { name: 'Approve', exact: true })).toBeEnabled()
    mutate(f, 'reviewer-permission')
    expect((await api(page, decision(f, id), 'POST', { decision: 'approve' })).status).toBe(403)
    expect(state(f).entity_role_votes).toHaveLength(1)
    expect(state(f).organization_role_assignments).toHaveLength(0)
    expect((await api(page, `${roles(f)}/approvals`)).body.data).toHaveLength(0)
    await page.reload()
    await entity(page, page, f)
    await expect(page.getByRole('button', { name: 'Approve', exact: true })).toHaveCount(0)
  })
  test('clearance execution revalidates beneficiary session epoch without elevation', async ({ page }) => {
    const f: Fixture = fixture('create', { assigned: true })

    await login(page, f.users.clearer)
    const change = await clearanceRequest(page, f)

    mutate(f, 'clearance-epoch')
    await login(page, f.users.clearReviewer)
    await clearanceVote(page, f, change, 'user', 'invalidated')
    expect(state(f).user_clearance_grants).toHaveLength(0)
    expect(state(f).authorization_clearance_changes.find(r => r.id === change.id)?.status).toBe('invalidated')
    await login(page, f.users.target)
    expect((await api(page, 'authorization-context')).body.decisions.find((d: Row) => d.business_id === f.business).clearance).toBe('normal')
  })
})
