import { createHmac } from 'node:crypto'

import { expect, test, type APIRequestContext, type Page } from '@playwright/test'

const backendBaseUrl = process.env.E2E_BACKEND_URL ?? 'http://127.0.0.1:19000'
const setupSecret = process.env.E2E_SETUP_SECRET ?? 'auth25-e2e-secret-0123456789-abcdef'
const password = 'Auth25-Owner-Password-879!'
let ownerCode = ''

test.describe.configure({ mode: 'serial', timeout: 120_000 })

test.describe('AUTH-25 browser acceptance', () => {
  async function backend(request: APIRequestContext, path: string, options?: Parameters<APIRequestContext['fetch']>[1]) {
    return request.fetch(`${backendBaseUrl}/api/v1/${path}`, options)
  }

  async function csrf(request: APIRequestContext): Promise<string> {
    const response = await backend(request, 'csrf')

    expect(response.ok()).toBeTruthy()

    return (await response.json()).token as string
  }

  async function setup(request: APIRequestContext, path: string, body: Record<string, string>) {
    const token = await csrf(request)

    return backend(request, path, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': token, 'X-Setup-Code': setupSecret },
      data: body,
    })
  }


  async function clickWithRetry(page: Page, button: string): Promise<number> {
    for (let attempt = 0; attempt < 2; attempt++) {
      const responsePromise = page.waitForResponse(response => response.url().endsWith('/api/v1/login') && response.request().method() === 'POST')

      await page.getByRole('button', { name: button }).click()
      const response = await responsePromise

      if (response.status() !== 429) return response.status()

      const retryAfter = Number(response.headers()['retry-after'] ?? '60')

      await new Promise(resolve => setTimeout(resolve, (Number.isFinite(retryAfter) ? retryAfter + 1 : 61) * 1000))
    }

    return 429
  }

  async function fillLogin(page: Page, code: string, identifier: string, secret: string) {
    await page.getByLabel('User Code*').fill(code)
    await page.getByLabel('Email, Username or Mobile Number*').fill(identifier)
    await page.getByLabel('Password*').fill(secret)
  }

  test('rejects invalid deployment secret without changing installation state', async ({ page, request }) => {
    const before = await backend(request, 'installation')

    expect(before.ok()).toBeTruthy()
    expect((await before.json()).stage).toBe('setup_required')

    await page.goto('/pages/portal-setup')
    await expect(page.getByRole('heading', { name: 'Portal Setup', exact: true })).toBeVisible()
    await page.getByLabel('Legal Name').fill('AUTH-25 E2E Portal')
    await page.getByLabel('Professional Name').fill('AUTH-25 E2E Portal')
    await page.getByLabel('Deployment Secret').fill('invalid-secret-that-is-long-enough-0123456789')
    await page.getByRole('button', { name: 'Continue to Owner Setup' }).click()
    await expect(page.locator('p[role="alert"]')).toContainText('deployment secret is invalid')

    const after = await backend(request, 'installation')

    expect((await after.json()).stage).toBe('setup_required')
  })

  test('configures the Main Portal and persists owner-required stage', async ({ page }) => {
    await page.goto('/pages/portal-setup')
    await expect(page.getByRole('heading', { name: 'Portal Setup', exact: true })).toBeVisible()
    await page.getByLabel('Legal Name').fill('AUTH-25 E2E Portal')
    await page.getByLabel('Professional Name').fill('AUTH-25 E2E Portal')
    await page.getByLabel('Deployment Secret').fill(setupSecret)
    await page.getByRole('button', { name: 'Continue to Owner Setup' }).click()
    await expect(page.getByRole('heading', { name: 'Owner Setup', exact: true })).toBeVisible()
    const installation = await page.request.get(`${backendBaseUrl}/api/v1/installation`)

    expect(await installation.json()).toEqual({ stage: 'owner_required' })
  })

  test('rejects a second portal setup attempt and invalid owner password', async ({ page, request }) => {
    await page.goto('/pages/portal-setup')
    const csrfResponse = await page.request.get(`${backendBaseUrl}/api/v1/csrf`)
    const csrfToken = (await csrfResponse.json()).token as string

    const duplicate = await page.request.post(`${backendBaseUrl}/api/v1/installation/setup`, {
      headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrfToken, 'X-Setup-Code': setupSecret },
      data: { legal_name: 'Duplicate', professional_name: 'Duplicate' },
    })

    expect(duplicate.status()).toBe(409)

    await expect(page.getByRole('heading', { name: 'Owner Setup', exact: true })).toBeVisible()
    await page.getByLabel('Owner Name').fill('AUTH-25 Owner')
    await page.getByLabel('Email').fill('auth25-owner@example.test')
    await page.getByLabel('Permanent Password').fill('short')
    await page.getByLabel('Deployment Secret').fill(setupSecret)
    await page.getByRole('button', { name: 'Create Portal Owner' }).click()
    await expect(page.getByLabel('Permanent Password')).toHaveJSProperty('validity.valid', false)
    await page.getByLabel('Permanent Password').fill('Auth25-Owner-Password-879!')

    const installation = await backend(request, 'installation')

    expect((await installation.json()).stage).toBe('owner_required')
  })

  test('creates the first owner, persists ready state, grants initial authority, and prevents replay', async ({ page, request }) => {
    await page.goto('/pages/portal-setup')
    await expect(page.getByRole('heading', { name: 'Owner Setup', exact: true })).toBeVisible()
    await page.getByLabel('Owner Name').fill('AUTH-25 Owner')
    await page.getByLabel('Email').fill('auth25-owner@example.test')
    await page.getByLabel('Permanent Password').fill(password)
    await page.getByLabel('Deployment Secret').fill(setupSecret)
    await page.getByRole('button', { name: 'Create Portal Owner' }).click()
    await expect(page.getByRole('heading', { name: 'Setup Complete', exact: true })).toBeVisible()
    await expect(page.getByText('Your assigned User Code', { exact: true })).toBeVisible()
    ownerCode = (await page.getByText(/^[A-Z]{2}[0-9]{4}$/).last().textContent())?.trim() ?? ''
    expect(ownerCode).toMatch(/^[A-Z]{2}[0-9]{4}$/)

    const installation = await backend(request, 'installation')

    expect((await installation.json()).stage).toBe('ready')
    const replay = await setup(request, 'installation/owner', { name: 'Replay', email: 'replay@example.test', password })

    expect(replay.status()).toBe(409)
  })

  test('rejects invalid credentials and accepts the persisted owner login', async ({ page }) => {
    await page.goto('/pages/auth/login-v3')
    await expect(page.getByRole('heading', { name: 'Sign in to CBM Portal' })).toBeVisible()
    await fillLogin(page, ownerCode, 'auth25-owner@example.test', 'Not-the-owner-password-879!')
    await page.getByRole('button', { name: 'Sign In to CBM Portal' }).click()
    await expect(page.locator('p[role="alert"]')).toContainText('Invalid login credentials or authenticator code.')

    const validPage = await page.context().newPage()

    await validPage.goto('/pages/auth/login-v3')
    await fillLogin(validPage, ownerCode, 'auth25-owner@example.test', password)
    await validPage.getByRole('button', { name: 'Sign In to CBM Portal' }).click()
    await expect(validPage.getByRole('status')).toContainText('Sign-in successful')

    const workspace = await validPage.request.get('/api/v1/workspace-access')

    expect(workspace.status()).toBe(200)
    expect((await workspace.json()).administration).toEqual(expect.arrayContaining(['services', 'businesses', 'users']))
    await validPage.close()
  })

  test('manages login identifiers, enforces disabled aliases, and invalidates logout sessions', async ({ page }) => {
    await page.goto('/pages/auth/login-v3')
    await fillLogin(page, ownerCode, 'auth25-owner@example.test', password)
    await page.getByRole('button', { name: 'Sign In to CBM Portal' }).click()
    await expect(page.getByRole('status')).toContainText('Sign-in successful')

    const identifiers = await page.request.get('/api/v1/me/login-identifiers')

    expect(identifiers.status()).toBe(200)
    expect(await identifiers.json()).toMatchObject({ email_login_enabled: true, username_login_enabled: false, mobile_login_enabled: false })

    const csrfToken = await csrf(page.request)

    const updated = await page.request.put('/api/v1/me/login-identifiers', {
      headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrfToken },
      data: {
        password,
        username: 'auth25.owner',
        mobile_number: '9876543210',
        email_login_enabled: false,
        username_login_enabled: true,
        mobile_login_enabled: true,
      },
    })

    expect(updated.status()).toBe(200)
    expect(await updated.json()).toMatchObject({ username: 'auth25.owner', mobile_number: '9876543210', email_login_enabled: false })

    const logout = await page.request.post('/api/v1/logout', { headers: { Accept: 'application/json', 'X-CSRF-TOKEN': await csrf(page.request) } })

    expect(logout.status()).toBe(204)
    expect((await page.request.get('/api/v1/workspace-access')).status()).toBe(401)

    const disabledEmail = await page.request.post('/api/v1/login', {
      headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': await csrf(page.request) },
      data: { code: ownerCode, identifier: 'auth25-owner@example.test', password },
    })

    expect(disabledEmail.status()).toBe(401)

    await page.goto('/pages/auth/login-v3')
    await fillLogin(page, ownerCode, 'auth25.owner', password)
    await page.getByRole('button', { name: 'Sign In to CBM Portal' }).click()
    await expect(page.getByRole('status')).toContainText('Sign-in successful')
    expect((await page.request.get('/api/v1/workspace-access')).status()).toBe(200)

    const persistedIdentifiers = await page.request.get('/api/v1/me/login-identifiers')

    expect(await persistedIdentifiers.json()).toMatchObject({ mobile_number: '9876543210', mobile_login_enabled: true })
    await page.request.post('/api/v1/logout', { headers: { Accept: 'application/json', 'X-CSRF-TOKEN': await csrf(page.request) } })

    await page.goto('/pages/auth/login-v3')
    await fillLogin(page, ownerCode, '9876543210', password)
    const mobileResponse = page.waitForResponse(response => response.url().endsWith('/api/v1/login') && response.request().method() === 'POST')

    await page.getByRole('button', { name: 'Sign In to CBM Portal' }).click()
    const mobileLogin = await mobileResponse

    if (mobileLogin.status() === 429) {
      const retryAfter = Number(mobileLogin.headers()['retry-after'])

      expect(retryAfter).toBeGreaterThan(0)
      await new Promise(resolve => setTimeout(resolve, (retryAfter + 1) * 1000))
      await page.getByRole('button', { name: 'Sign In to CBM Portal' }).click()
    }

    await expect(page.getByRole('status')).toContainText('Sign-in successful')
    const beforeRejectedChange = await (await page.request.get('/api/v1/me/login-identifiers')).json()

    const rejectedChange = await page.request.put('/api/v1/me/login-identifiers', {
      headers: { Accept: 'application/json', 'X-CSRF-TOKEN': await csrf(page.request) },
      data: { password: 'Incorrect-Password-879!', mobile_login_enabled: false },
    })

    expect(rejectedChange.status()).toBe(403)
    expect(await (await page.request.get('/api/v1/me/login-identifiers')).json()).toEqual(beforeRejectedChange)

    const noLoginMethod = await page.request.put('/api/v1/me/login-identifiers', {
      headers: { Accept: 'application/json', 'X-CSRF-TOKEN': await csrf(page.request) },
      data: { password, email_login_enabled: false, username_login_enabled: false, mobile_login_enabled: false },
    })

    expect(noLoginMethod.status()).toBe(422)
    expect(await (await page.request.get('/api/v1/me/login-identifiers')).json()).toEqual(beforeRejectedChange)
  })

  test('enforces populated hierarchy isolation, role administration, labels, and notification boundaries', async ({ page }) => {
    const createBusiness = async (body: Record<string, unknown>) => {
      const response = await page.request.post('/api/v1/businesses', {
        headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': await csrf(page.request) },
        data: body,
      })

      expect(response.status()).toBe(201)

      return (await response.json()).id as string
    }

    await page.goto('/pages/auth/login-v3')
    await fillLogin(page, ownerCode, 'auth25.owner', password)
    await page.getByRole('button', { name: 'Sign In to CBM Portal' }).click()
    await expect(page.getByRole('status')).toContainText('Sign-in successful')

    const subPortal = await createBusiness({ kind: 'Sub-Portal', professional_name: 'AUTH-25 Sub-Portal', legal_name: 'AUTH-25 Sub-Portal', new_owner_name: 'AUTH-25 Owner' })
    const organization = await createBusiness({ kind: 'Organization', professional_name: 'AUTH-25 Organization', legal_name: 'AUTH-25 Organization', provider_id: subPortal, new_owner_name: 'AUTH-25 Owner' })
    const distributor = await createBusiness({ kind: 'Distributor', professional_name: 'AUTH-25 Distributor', parent_id: organization })
    const shop = await createBusiness({ kind: 'Shop', professional_name: 'AUTH-25 Shop', parent_id: organization })

    const directory = await page.request.get('/api/v1/businesses')

    expect(directory.status()).toBe(200)
    const directoryBody = await directory.json()

    expect(JSON.stringify(directoryBody)).toContain(shop)
    const portal = directoryBody.data.find((entity: { kind: string }) => entity.kind === 'Main Portal').id as string

    const contexts = await page.request.get('/api/v1/authorization/entities')

    expect(contexts.status()).toBe(200)
    expect(JSON.stringify(await contexts.json())).toContain(organization)

    const roles = await page.request.get(`/api/v1/entities/${portal}/roles`)

    expect(roles.status()).toBe(200)

    const catalogue = await page.request.get(`/api/v1/entities/${portal}/roles/catalogue`)

    expect(catalogue.status()).toBe(200)
    const catalogueBody = await catalogue.json()
    const roleAction = catalogueBody.data[0] as string

    expect(roleAction).toBeTruthy()
    expect(catalogueBody.labels[roleAction]).toBeTruthy()

    const role = await page.request.post(`/api/v1/entities/${portal}/roles`, {
      headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': await csrf(page.request) },
      data: { name: 'AUTH-25 Portal Operator', actions: [], grant_actions: [] },
    })

    expect(role.status(), await role.text()).toBe(201)
    const roleId = (await role.json()).id as string

    const wrongEntity = await page.request.get(`/api/v1/entities/${distributor}/roles/${roleId}/assignments`)

    expect(wrongEntity.status()).toBe(404)
    const outsiderNotification = await page.request.get(`/api/v1/entities/${shop}/notifications`)

    expect(outsiderNotification.status()).toBe(403)
    const notification = await page.request.get(`/api/v1/entities/${portal}/notifications`)

    expect(notification.status()).toBe(200)
    expect((await notification.json()).channels).toEqual(['email'])

    const lifecycle = await page.request.get(`/api/v1/businesses/${organization}/lifecycle`)

    expect(lifecycle.status()).toBe(200)
    expect((await lifecycle.json()).state).toBe('Draft')
  })

  test('enforces real browser MFA challenge and one-time-code replay protection', async ({ page }) => {
    await page.request.post('/api/v1/logout', { headers: { Accept: 'application/json', 'X-CSRF-TOKEN': await csrf(page.request) } })
    await page.goto('/pages/auth/login-v3')
    await fillLogin(page, ownerCode, 'auth25.owner', password)
    await clickWithRetry(page, 'Sign In to CBM Portal')
    await expect(page.getByRole('status')).toContainText('Sign-in successful')

    const prepare = await page.request.post('/api/v1/authenticator/prepare', {
      headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': await csrf(page.request) },
      data: { password },
    })

    expect(prepare.status()).toBe(200)
    const setupKey = (await prepare.json()).setup_key as string

    expect(setupKey).toMatch(/^[A-Z2-7]{32}$/)

    const alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567'
    const bits = [...setupKey].map(char => alphabet.indexOf(char).toString(2).padStart(5, '0')).join('')
    const secret = Buffer.from(bits.match(/.{8}/g)?.map(byte => parseInt(byte, 2)) ?? [])

    const codeFor = (step: number) => {
      const counter = Buffer.alloc(8)

      counter.writeBigUInt64BE(BigInt(step))
      const digest = createHmac('sha1', secret).update(counter).digest()
      const offset = digest[digest.length - 1] & 0x0f

      return String((digest.readUInt32BE(offset) & 0x7fffffff) % 1000000).padStart(6, '0')
    }

    const currentStep = Math.floor(Date.now() / 30000)

    const confirmation = await page.request.post('/api/v1/authenticator/confirm', {
      headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': await csrf(page.request) },
      data: { password, code: codeFor(currentStep) },
    })

    expect(confirmation.status()).toBe(200)

    await page.request.post('/api/v1/logout', { headers: { Accept: 'application/json', 'X-CSRF-TOKEN': await csrf(page.request) } })
    await page.goto('/pages/auth/login-v3')
    await fillLogin(page, ownerCode, 'auth25.owner', password)
    await page.getByRole('button', { name: 'Sign In to CBM Portal' }).click()
    await expect(page.getByLabel('Authenticator Code*')).toBeVisible()
    const expiredCode = codeFor(Math.floor(Date.now() / 30000) - 10)
    const expiredResponse = page.waitForResponse(response => response.url().endsWith('/api/v1/login') && response.request().method() === 'POST')

    await page.getByLabel('Authenticator Code*').fill(expiredCode)
    await page.getByRole('button', { name: 'Verify and Sign In' }).click()
    expect((await expiredResponse).status()).toBe(401)
    expect((await page.request.get('/api/v1/workspace-access')).status()).toBe(401)
    await expect(page.getByLabel('Authenticator Code*')).toBeVisible()
    const loginStep = Math.floor(Date.now() / 30000) + 1
    const loginCode = codeFor(loginStep)

    await page.getByLabel('Authenticator Code*').fill(loginCode)
    await clickWithRetry(page, 'Verify and Sign In')
    await expect(page.getByRole('status')).toContainText('Sign-in successful')

    await page.request.post('/api/v1/logout', { headers: { Accept: 'application/json', 'X-CSRF-TOKEN': await csrf(page.request) } })

    const replay = await page.request.post('/api/v1/login', {
      headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': await csrf(page.request) },
      data: { code: ownerCode, identifier: 'auth25.owner', password, authenticator_code: loginCode },
    })

    expect(replay.status()).toBe(401)
  })

  test('protects authorization API responses for unauthenticated browser sessions', async ({ browser, request }) => {
    const context = await browser.newContext()
    const page = await context.newPage()

    // An unauthenticated browser must not reach the protected authorization surface: the
    // authenticated-access boundary redirects to login, and the protected API returns 401.
    await page.goto('/apps/permissions')
    await expect(page.getByRole('heading', { name: 'Sign in to CBM Portal' })).toBeVisible()
    const response = await request.get(`${backendBaseUrl}/api/v1/authorization/permissions`)

    expect(response.status()).toBe(401)
    await context.close()
  })
})
