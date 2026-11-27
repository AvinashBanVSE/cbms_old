import { render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { describe, expect, it, vi } from 'vitest'

import { RestrictionAdministration } from './restriction-administration'

function json(value: unknown, ok = true, status = 200) {
  return { ok, status, json: vi.fn().mockResolvedValue(value) }
}

const deny = { id: 'deny-1', user_id: 'u-1', user_code: 'AA0001', action: 'mapping.history.view', reason: 'Security review', expires_at: null }
const exception = { id: 'exc-1', user_id: 'u-1', action: 'mapping.history.view', scope: 'record', selector: null, target_id: 'm-1', active: true, expires_at: null, version: 1 }

function jsonWithPaging(value: unknown) {
  return { data: value, next_page_url: null, prev_page_url: null }
}

describe('RestrictionAdministration', () => {
  it('submits a reasoned removal request for independent review', async () => {
    const fetchMock = vi.fn((url: string, init?: RequestInit) => {
      if (init?.method === 'POST' && url.includes('/csrf')) return Promise.resolve(json({ token: 'csrf' }))
      if (init?.method === 'DELETE') return Promise.resolve(json({ status: 'pending' }))
      if (url.includes('/exceptions')) return Promise.resolve(json(jsonWithPaging([])))
      if (url.includes('/denies')) return Promise.resolve(json(jsonWithPaging([deny])))

      return Promise.resolve(json({}))
    })

    vi.stubGlobal('fetch', fetchMock)
    render(<RestrictionAdministration business='biz-1' labels={{ 'mapping.history.view': 'View mapping history' }} busy={false} setBusy={() => {}} />)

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
      if (init?.method === 'POST') return Promise.resolve(json({ status: 'executed' }))
      if (url.includes('/exceptions')) return Promise.resolve(json(jsonWithPaging([])))
      if (url.includes('/denies')) return Promise.resolve(json(jsonWithPaging([deny])))

      return Promise.resolve(json({}))
    })

    vi.stubGlobal('fetch', fetchMock)
    render(<RestrictionAdministration business='biz-1' labels={{}} busy={false} setBusy={() => {}} />)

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
      if (url.includes('/exceptions')) return Promise.resolve(json(jsonWithPaging([exception])))
      if (url.includes('/denies')) return Promise.resolve(json(jsonWithPaging([deny])))

      return Promise.resolve(json({}))
    })

    vi.stubGlobal('fetch', fetchMock)
    render(<RestrictionAdministration business='biz-1' labels={{ 'mapping.history.view': 'View mapping history' }} busy={false} setBusy={() => {}} />)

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
      if (url.includes('/exceptions')) return Promise.resolve(json(jsonWithPaging([])))
      if (url.includes('/denies')) return Promise.resolve(json(jsonWithPaging([deny])))

      return Promise.resolve(json({}))
    })

    vi.stubGlobal('fetch', fetchMock)
    render(<RestrictionAdministration business='biz-1' labels={{}} busy={false} setBusy={() => {}} />)

    await userEvent.click(await screen.findByRole('button', { name: 'Manage' }))
    await userEvent.type(screen.getByLabelText('Reason'), 'Temporary restriction')
    expect(screen.getByRole('button', { name: 'Schedule expiry' })).toBeDisabled()
    expect(fetchMock.mock.calls.some(call => String(call[0]).includes('/expiry'))).toBe(false)
  })
})
