import { render, screen, waitFor } from '@testing-library/react'

import userEvent from '@testing-library/user-event'
import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest'

import LoginV3Form from './login-v3-form'

const mockReplace = vi.fn()
const mockPush = vi.fn()
const mockRefresh = vi.fn(async () => {})

vi.mock('next/navigation', () => ({
  useRouter: () => ({ replace: mockReplace, push: mockPush })
}))

vi.mock('@/contexts/sessionContext', () => ({
  useSession: () => ({ refresh: mockRefresh })
}))

function mockJson(body: unknown, status = 200) {
  return { ok: status >= 200 && status < 300, status, json: vi.fn().mockResolvedValue(body) }
}

// Drives the credential form with the given values.
async function submitCredentials(code = 'AA0001', identifier = 'user@example.com', password = 'Secret!123') {
  await userEvent.type(screen.getByLabelText('User Code*'), code)
  await userEvent.type(screen.getByLabelText('Email, Username or Mobile Number*'), identifier)
  await userEvent.type(screen.getByLabelText('Password*'), password)
  await userEvent.click(screen.getByRole('button', { name: /Sign In|Verify and Sign In/ }))
}

describe('LoginV3Form', () => {
  beforeEach(() => { vi.restoreAllMocks(); mockReplace.mockClear(); mockPush.mockClear(); mockRefresh.mockClear() })
  afterEach(() => { vi.restoreAllMocks(); mockReplace.mockClear(); mockPush.mockClear(); mockRefresh.mockClear() })

  it('bootstraps CSRF and submits credentials with the token attached', async () => {
    const fetchMock = vi.fn()
      .mockResolvedValueOnce(mockJson({ token: 'csrf-1' }))
      .mockResolvedValueOnce(mockJson({}, 204))

    vi.stubGlobal('fetch', fetchMock)
    render(<LoginV3Form />)

    await submitCredentials()

    await waitFor(() => expect(screen.getByRole('status')).toHaveTextContent('Sign-in successful'))
    expect(fetchMock.mock.calls[0][0]).toBe('/api/v1/csrf')
    const [, loginInit] = fetchMock.mock.calls[1] as [string, RequestInit]
    const loginHeaders = loginInit.headers as Record<string, string>

    expect(loginInit.method).toBe('POST')
    expect(loginHeaders['X-CSRF-TOKEN']).toBe('csrf-1')
    expect(JSON.parse(loginInit.body as string)).toEqual({ code: 'AA0001', identifier: 'user@example.com', password: 'Secret!123' })
  })

  it('advances to the authenticator stage on a 202 authenticator_required response', async () => {
    const fetchMock = vi.fn()
      .mockResolvedValueOnce(mockJson({ token: 'csrf-1' }))
      .mockResolvedValueOnce(mockJson({ stage: 'authenticator_required' }, 202))

    vi.stubGlobal('fetch', fetchMock)
    render(<LoginV3Form />)

    await submitCredentials()
    await waitFor(() => expect(screen.getByLabelText('Authenticator Code*')).toBeInTheDocument())
    expect(screen.getByRole('button', { name: 'Verify and Sign In' })).toBeInTheDocument()
  })

  it('requires a 6-digit authenticator code before verifying', async () => {
    const fetchMock = vi.fn()
      .mockResolvedValueOnce(mockJson({ token: 'csrf-1' }))
      .mockResolvedValueOnce(mockJson({ stage: 'authenticator_required' }, 202))

    vi.stubGlobal('fetch', fetchMock)
    render(<LoginV3Form />)

    await submitCredentials()
    await waitFor(() => expect(screen.getByLabelText('Authenticator Code*')).toBeInTheDocument())

    const authenticatorInput = screen.getByLabelText('Authenticator Code*')

    expect(authenticatorInput).toHaveAttribute('maxLength', '6')
    await userEvent.type(authenticatorInput, 'abc123')
    expect(authenticatorInput).toHaveValue('123')
  })

  it('surfaces an invalid credential error on 401', async () => {
    const fetchMock = vi.fn()
      .mockResolvedValueOnce(mockJson({ token: 'csrf-1' }))
      .mockResolvedValueOnce(mockJson({}, 401))

    vi.stubGlobal('fetch', fetchMock)
    render(<LoginV3Form />)

    await submitCredentials()
    await waitFor(() => expect(screen.getByRole('alert')).toHaveTextContent('Invalid login credentials or authenticator code.'))
  })

  it('surfaces a rate-limit error on 429', async () => {
    const fetchMock = vi.fn()
      .mockResolvedValueOnce(mockJson({ token: 'csrf-1' }))
      .mockResolvedValueOnce(mockJson({}, 429))

    vi.stubGlobal('fetch', fetchMock)
    render(<LoginV3Form />)

    await submitCredentials()
    await waitFor(() => expect(screen.getByRole('alert')).toHaveTextContent('Too many attempts'))
  })

  it('surfaces a validation error on 422', async () => {
    const fetchMock = vi.fn()
      .mockResolvedValueOnce(mockJson({ token: 'csrf-1' }))
      .mockResolvedValueOnce(mockJson({}, 422))

    vi.stubGlobal('fetch', fetchMock)
    render(<LoginV3Form />)

    await submitCredentials()
    await waitFor(() => expect(screen.getByRole('alert')).toHaveTextContent('Please verify your User Code'))
  })

  it('surfaces a secure-session error when CSRF bootstrap fails', async () => {
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue({ ok: false, status: 503, json: vi.fn().mockResolvedValue({}) }))
    render(<LoginV3Form />)

    await submitCredentials()
    await waitFor(() => expect(screen.getByRole('alert')).toHaveTextContent('Unable to initialize a secure login session.'))
  })

  it('enters authenticator enrollment and prepares a setup key', async () => {
    const fetchMock = vi.fn()
      .mockResolvedValueOnce(mockJson({ token: 'csrf-1' }))
      .mockResolvedValueOnce(mockJson({ stage: 'authenticator_enrollment_required' }, 202))
      .mockResolvedValueOnce(mockJson({ token: 'csrf-2' }))
      .mockResolvedValueOnce(mockJson({ setup_key: 'JBSWY3DPEHPK3PXP' }))

    vi.stubGlobal('fetch', fetchMock)
    render(<LoginV3Form />)

    await submitCredentials()
    await waitFor(() => expect(screen.getByRole('button', { name: 'Set Up Authenticator' })).toBeInTheDocument())

    // Password already captured at the credential stage; enroll reuses it.
    await userEvent.click(screen.getByRole('button', { name: 'Set Up Authenticator' }))

    await waitFor(() => expect(screen.getByLabelText('Authenticator setup key')).toHaveTextContent('JBSWY3DPEHPK3PXP'))
    const [, prepareInit] = fetchMock.mock.calls.find(([url, init]) => (init as RequestInit | undefined)?.method === 'POST' && String(url).includes('/authenticator/prepare')) as [string, RequestInit]

    expect((prepareInit.headers as Record<string, string>)['X-CSRF-TOKEN']).toBe('csrf-2')
    expect(JSON.parse(prepareInit.body as string)).toEqual({ password: 'Secret!123' })
  })

  it('confirms authenticator enrollment and returns to the credential stage', async () => {
    const fetchMock = vi.fn()
      .mockResolvedValueOnce(mockJson({ token: 'csrf-1' }))
      .mockResolvedValueOnce(mockJson({ stage: 'authenticator_enrollment_required' }, 202))
      .mockResolvedValueOnce(mockJson({ token: 'csrf-2' }))
      .mockResolvedValueOnce(mockJson({ setup_key: 'JBSWY3DPEHPK3PXP' }))
      .mockResolvedValueOnce(mockJson({ token: 'csrf-3' }))
      .mockResolvedValueOnce(mockJson({}, 200))

    vi.stubGlobal('fetch', fetchMock)
    render(<LoginV3Form />)

    await submitCredentials()
    await waitFor(() => expect(screen.getByRole('button', { name: 'Set Up Authenticator' })).toBeInTheDocument())

    await userEvent.click(screen.getByRole('button', { name: 'Set Up Authenticator' }))
    await waitFor(() => expect(screen.getByLabelText('Authenticator Code*')).toBeInTheDocument())

    await userEvent.type(screen.getByLabelText('Authenticator Code*'), '123456')
    await userEvent.click(screen.getByRole('button', { name: 'Enable Authenticator' }))

    await waitFor(() => expect(screen.getByRole('status')).toHaveTextContent('Authenticator enabled'))
    const [, confirmInit] = fetchMock.mock.calls.find(([url, init]) => (init as RequestInit | undefined)?.method === 'POST' && String(url).includes('/authenticator/confirm')) as [string, RequestInit]

    expect(JSON.parse(confirmInit.body as string)).toEqual({ password: 'Secret!123', code: '123456' })
  })

  it('refreshes SessionContext before navigating on successful Owner/Org-user authentication (redirect regression)', async () => {
    // Guards the corrected defect: a 204 login must refresh the session context and only then
    // navigate to the protected dashboard. Navigating before the refresh left AuthGate on the
    // stale unauthenticated status and bounced the newly-authenticated User back to login.
    const fetchMock = vi.fn()
      .mockResolvedValueOnce(mockJson({ token: 'csrf-1' }))
      .mockResolvedValueOnce(mockJson({}, 204))

    vi.stubGlobal('fetch', fetchMock)
    render(<LoginV3Form />)

    await submitCredentials()

    await waitFor(() => expect(mockReplace).toHaveBeenCalledWith('/pages/main-portal-dashboard'))
    expect(mockRefresh).toHaveBeenCalledTimes(1)
    expect(mockRefresh.mock.invocationCallOrder[0]).toBeLessThan(mockReplace.mock.invocationCallOrder[0])
  })

  it('does not refresh or navigate to the dashboard on a 202 authenticator_required response', async () => {
    // MFA and other incomplete authentication responses must never establish authenticated
    // access — refresh()/replace() to the protected dashboard are reserved for a full 204 login.
    const fetchMock = vi.fn()
      .mockResolvedValueOnce(mockJson({ token: 'csrf-1' }))
      .mockResolvedValueOnce(mockJson({ stage: 'authenticator_required' }, 202))

    vi.stubGlobal('fetch', fetchMock)
    render(<LoginV3Form />)

    await submitCredentials()

    await waitFor(() => expect(screen.getByLabelText('Authenticator Code*')).toBeInTheDocument())
    expect(mockRefresh).not.toHaveBeenCalled()
    expect(mockReplace).not.toHaveBeenCalled()
    expect(mockReplace).not.toHaveBeenCalledWith('/pages/main-portal-dashboard')
  })

  it('does not refresh or navigate on a failed credential login', async () => {
    const fetchMock = vi.fn()
      .mockResolvedValueOnce(mockJson({ token: 'csrf-1' }))
      .mockResolvedValueOnce(mockJson({}, 401))

    vi.stubGlobal('fetch', fetchMock)
    render(<LoginV3Form />)

    await submitCredentials()

    await waitFor(() => expect(screen.getByRole('alert')).toHaveTextContent('Invalid login credentials or authenticator code.'))
    expect(mockRefresh).not.toHaveBeenCalled()
    expect(mockReplace).not.toHaveBeenCalledWith('/pages/main-portal-dashboard')
  })
})
