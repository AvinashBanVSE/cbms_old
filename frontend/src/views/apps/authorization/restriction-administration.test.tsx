import { fireEvent, render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { describe, expect, it, vi } from 'vitest'

import { RestrictionAdministration } from './restriction-administration'

function json(value: unknown, ok = true, status = 200) {
  return { ok, status, json: vi.fn().mockResolvedValue(value) }
}

const deny = { id: 'deny-1', user_id: 'u-1', user_code: 'AA0001', action: 'mapping.history.view', reason: 'Security review', expires_at: null }
const exception = { id: 'exc-1', user_id: 'u-1', action: 'mapping.history.view', scope: 'record', selector: null, target_id: 'm-1', active: true, expires_at: null, version: 1 }
const catalogue = { data: [], labels: { 'mapping.history.view': 'View mapping history' }, deniable: ['mapping.history.view'], inactive: [] }

function jsonWithPaging(value: unknown) {
  return { data: value, next_page_url: null, prev_page_url: null }
}

function renderAdmin(labels: Record<string, string> = catalogue.labels) {
  return render(<RestrictionAdministration entity={{ id: 'biz-1', professional_name: 'Shop', kind: 'business' }} catalogue={{ ...catalogue, labels }} busy={false} setBusy={() => {}} />)
}

describe('RestrictionAdministration', () => {
  it('creates an initial Direct Deny for an eligible user without an existing row', async () => {
    const fetchMock = vi.fn((url: string, init?: RequestInit) => {
      if (init?.method === 'POST' && url.includes('/csrf')) return Promise.resolve(json({ token: 'csrf' }))
      if (init?.method === 'POST' && url.includes('/denies')) return Promise.resolve(json({ id: 'new-deny', denied: true }, true, 201))
      if (url.includes('/denies/candidates')) return Promise.resolve(json(jsonWithPaging([{ id: 'u-9', label: 'ZZ9001' }])))
      if (url.includes('/exceptions')) return Promise.resolve(json(jsonWithPaging([])))
      if (url.includes('/denies')) return Promise.resolve(json(jsonWithPaging([])))

      return Promise.resolve(json({}))
    })

    vi.stubGlobal('fetch', fetchMock)
    renderAdmin()

    await userEvent.type(await screen.findByLabelText('Find user code'), 'ZZ')
    await userEvent.selectOptions(await screen.findByLabelText('Eligible user'), 'u-9')
    await userEvent.selectOptions(screen.getByLabelText('Permission'), 'mapping.history.view')
    await userEvent.type(screen.getByLabelText('Restriction reason'), 'Security restriction')
    await userEvent.click(screen.getByRole('button', { name: 'Create restriction' }))

    await waitFor(() => expect(screen.getByRole('status')).toHaveTextContent('Applied.'))
    const [url, request] = fetchMock.mock.calls.find(call => (call[1] as RequestInit | undefined)?.method === 'POST' && String(call[0]).endsWith('/roles/denies')) as [string, RequestInit]

    expect(url).toContain('/roles/denies')
    expect(JSON.parse(String(request.body))).toEqual({ user_id: 'u-9', action: 'mapping.history.view', reason: 'Security restriction' })
  })

  it('blocks creation when the eligible user already holds that restriction', async () => {
    const fetchMock = vi.fn((url: string, init?: RequestInit) => {
      if (init?.method === 'POST' && url.includes('/csrf')) return Promise.resolve(json({ token: 'csrf' }))
      if (url.includes('/denies/candidates')) return Promise.resolve(json(jsonWithPaging([{ id: 'u-1', label: 'AA0001' }])))
      if (url.includes('/exceptions')) return Promise.resolve(json(jsonWithPaging([])))
      if (url.includes('/denies')) return Promise.resolve(json(jsonWithPaging([deny])))

      return Promise.resolve(json({}))
    })

    vi.stubGlobal('fetch', fetchMock)
    renderAdmin()

    await userEvent.type(await screen.findByLabelText('Find user code'), 'AA')
    await userEvent.selectOptions(await screen.findByLabelText('Eligible user'), 'u-1')
    await userEvent.selectOptions(screen.getByLabelText('Permission'), 'mapping.history.view')
    await userEvent.type(screen.getByLabelText('Restriction reason'), 'Duplicate')
    await userEvent.click(screen.getByRole('button', { name: 'Create restriction' }))

    await waitFor(() => expect(screen.getByRole('status')).toHaveTextContent(/already has this restriction/i))
    expect(fetchMock.mock.calls.some(call => (call[1] as RequestInit | undefined)?.method === 'POST' && !(String(call[0]).includes('/csrf')))).toBe(false)
  })

  it('submits a reasoned removal request for independent review', async () => {
    const fetchMock = vi.fn((url: string, init?: RequestInit) => {
      if (init?.method === 'POST' && url.includes('/csrf')) return Promise.resolve(json({ token: 'csrf' }))
      if (init?.method === 'DELETE') return Promise.resolve(json({ status: 'pending' }))
      if (url.includes('/denies/candidates')) return Promise.resolve(json(jsonWithPaging([])))
      if (url.includes('/exceptions')) return Promise.resolve(json(jsonWithPaging([])))
      if (url.includes('/denies')) return Promise.resolve(json(jsonWithPaging([deny])))

      return Promise.resolve(json({}))
    })

    vi.stubGlobal('fetch', fetchMock)
    renderAdmin()

    await userEvent.click(await screen.findByRole('button', { name: 'Manage' }))
    await userEvent.type(screen.getByLabelText('Reason'), 'No longer required')
    await userEvent.click(screen.getByRole('button', { name: 'Request removal' }))

    await waitFor(() => expect(screen.getByRole('status')).toHaveTextContent('Submitted for independent review.'))
    const [url, request] = fetchMock.mock.calls.find(call => (call[1] as RequestInit | undefined)?.method === 'DELETE') as [string, RequestInit]

    expect(url).toContain('/roles/denies/deny-1')
    expect(JSON.parse(String(request.body))).toEqual({ reason: 'No longer required' })
  })

  it('gates exception requests behind a waiver target and reason', async () => {
    const fetchMock = vi.fn((url: string, init?: RequestInit) => {
      if (init?.method === 'POST' && url.includes('/csrf')) return Promise.resolve(json({ token: 'csrf' }))
      if (init?.method === 'POST' && url.includes('/exceptions')) return Promise.resolve(json({ status: 'executed' }))
      if (init?.method === 'POST') return Promise.resolve(json({ id: 'new-deny', denied: true }, true, 201))
      if (url.includes('/denies/candidates')) return Promise.resolve(json(jsonWithPaging([])))
      if (url.includes('/exceptions')) return Promise.resolve(json(jsonWithPaging([])))
      if (url.includes('/denies')) return Promise.resolve(json(jsonWithPaging([deny])))

      return Promise.resolve(json({}))
    })

    vi.stubGlobal('fetch', fetchMock)
    renderAdmin({})

    await userEvent.click(await screen.findByRole('button', { name: 'Manage' }))
    const requestException = screen.getByRole('button', { name: 'Request exception' })

    expect(requestException).toBeDisabled()

    await userEvent.type(screen.getByLabelText('Reason'), 'One-off reconciliation')
    await userEvent.type(screen.getByLabelText('Mapping record'), 'm-1')
    await userEvent.click(requestException)

    await waitFor(() => expect(screen.getByRole('status')).toHaveTextContent('Applied.'))
    const [url, request] = fetchMock.mock.calls.find(call => (call[1] as RequestInit | undefined)?.method === 'POST' && String(call[0]).includes('/exceptions')) as [string, RequestInit]

    expect(url).toContain('/roles/denies/exceptions')
    expect(JSON.parse(String(request.body))).toEqual({
      user_id: 'u-1', action: 'mapping.history.view', scope: 'record', target_id: 'm-1',
      reason: 'One-off reconciliation', expected_version: 0,
    })
  })

  it('revokes an active exception with a required reason', async () => {
    const fetchMock = vi.fn((url: string, init?: RequestInit) => {
      if (init?.method === 'POST' && url.includes('/csrf')) return Promise.resolve(json({ token: 'csrf' }))
      if (init?.method === 'DELETE') return Promise.resolve(json({ active: false }))
      if (url.includes('/denies/candidates')) return Promise.resolve(json(jsonWithPaging([])))
      if (url.includes('/exceptions')) return Promise.resolve(json(jsonWithPaging([exception])))
      if (url.includes('/denies')) return Promise.resolve(json(jsonWithPaging([deny])))

      return Promise.resolve(json({}))
    })

    vi.stubGlobal('fetch', fetchMock)
    renderAdmin()

    const revoke = await screen.findByRole('button', { name: 'Revoke exception' })

    expect(revoke).toBeDisabled()
    await userEvent.type(screen.getByLabelText('Revocation reason'), 'Review complete')
    await userEvent.click(revoke)

    await waitFor(() => expect(screen.getByRole('status')).toHaveTextContent('Exception revoked.'))
    const [url, request] = fetchMock.mock.calls.find(call => (call[1] as RequestInit | undefined)?.method === 'DELETE') as [string, RequestInit]

    expect(url).toContain('/roles/denies/exceptions/exc-1')
    expect(JSON.parse(String(request.body))).toEqual({ reason: 'Review complete' })
  })

  it('requires a future timestamp before scheduling an expiry', async () => {
    const fetchMock = vi.fn((url: string) => {
      if (url.includes('/denies/candidates')) return Promise.resolve(json(jsonWithPaging([])))
      if (url.includes('/exceptions')) return Promise.resolve(json(jsonWithPaging([])))
      if (url.includes('/denies')) return Promise.resolve(json(jsonWithPaging([deny])))

      return Promise.resolve(json({}))
    })

    vi.stubGlobal('fetch', fetchMock)
    renderAdmin({})

    await userEvent.click(await screen.findByRole('button', { name: 'Manage' }))
    await userEvent.type(screen.getByLabelText('Reason'), 'Temporary restriction')
    expect(screen.getByRole('button', { name: 'Schedule expiry' })).toBeDisabled()
    expect(fetchMock.mock.calls.some(call => String(call[0]).includes('/expiry'))).toBe(false)
  })

  it('schedules a future expiry for an active deny', async () => {
    const fetchMock = vi.fn((url: string, init?: RequestInit) => {
      if (init?.method === 'POST' && url.includes('/csrf')) return Promise.resolve(json({ token: 'csrf' }))
      if (init?.method === 'POST') return Promise.resolve(json({ status: 'pending' }))
      if (url.includes('/denies/candidates')) return Promise.resolve(json(jsonWithPaging([])))
      if (url.includes('/exceptions')) return Promise.resolve(json(jsonWithPaging([])))
      if (url.includes('/denies')) return Promise.resolve(json(jsonWithPaging([deny])))

      return Promise.resolve(json({}))
    })

    vi.stubGlobal('fetch', fetchMock)
    renderAdmin()

    await userEvent.click(await screen.findByRole('button', { name: 'Manage' }))
    const future = new Date(Date.now() + 60 * 60 * 1000)

    // Derive the time components from `future` (not a fixed clock time) so the stamp is always
    // genuinely ahead of Date.now(), which futureExpiry() correctly enforces.
    const pad = (n: number) => String(n).padStart(2, '0')
    const stamp = `${future.getFullYear()}-${pad(future.getMonth() + 1)}-${pad(future.getDate())}T${pad(future.getHours())}:${pad(future.getMinutes())}`

    await userEvent.type(screen.getByLabelText('Reason'), 'Temporary restriction')

    // jsdom cannot type datetime-local per-segment; set the value directly so futureExpiry() passes.
    const expiryInput = screen.getByLabelText('Expires at') as HTMLInputElement

    fireEvent.change(expiryInput, { target: { value: stamp } })
    await userEvent.click(screen.getByRole('button', { name: 'Schedule expiry' }))

    await waitFor(() => expect(screen.getByRole('status')).toHaveTextContent('Submitted for independent review.'))
    const [url, request] = fetchMock.mock.calls.find(([target]) => String(target).includes('/expiry')) as [string, RequestInit]

    expect(url).toContain('/roles/denies/deny-1/expiry')
    expect(JSON.parse(String(request.body))).toMatchObject({ reason: 'Temporary restriction' })
    expect(JSON.parse(String(request.body)).expires_at).toBeTruthy()
  })

  it('requests a selected-records exception with a comma separated target list', async () => {
    const fetchMock = vi.fn((url: string, init?: RequestInit) => {
      if (init?.method === 'POST' && url.includes('/csrf')) return Promise.resolve(json({ token: 'csrf' }))
      if (init?.method === 'POST') return Promise.resolve(json({ status: 'pending' }))
      if (url.includes('/denies/candidates')) return Promise.resolve(json(jsonWithPaging([])))
      if (url.includes('/exceptions')) return Promise.resolve(json(jsonWithPaging([])))
      if (url.includes('/denies')) return Promise.resolve(json(jsonWithPaging([deny])))

      return Promise.resolve(json({}))
    })

    vi.stubGlobal('fetch', fetchMock)
    renderAdmin()

    await userEvent.click(await screen.findByRole('button', { name: 'Manage' }))
    await userEvent.type(screen.getByLabelText('Reason'), 'Narrower context approved')
    await userEvent.selectOptions(screen.getByLabelText('Waiver scope'), 'selector')
    await userEvent.type(screen.getByLabelText('Mapping records (comma separated)'), 'm-1, m-2')
    await userEvent.click(screen.getByRole('button', { name: 'Request exception' }))

    await waitFor(() => expect(screen.getByRole('status')).toHaveTextContent('Submitted for independent review.'))
    const [, request] = fetchMock.mock.calls.find(([target, init]) => String(target).includes('/exceptions') && (init as RequestInit | undefined)?.method === 'POST') as [string, RequestInit]

    expect(JSON.parse(String(request.body))).toMatchObject({ scope: 'selector', target_ids: ['m-1', 'm-2'] })
  })
})
