import { render, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { describe, expect, it, vi } from 'vitest'

import { LivePermissionsApp } from './permissions'

function json(value: unknown, ok = true, status = 200) {
  return { ok, status, json: vi.fn().mockResolvedValue(value) }
}

const permission = { id: 'perm-1', code: 'users.view', name: 'View users', contexts: [{ entity_kind: 'Organization' }], active: true, assignable: true, version: 3 }

function page(data: unknown[] = []) {
  return { data, next_page_url: null, prev_page_url: null }
}

describe('LivePermissionsApp', () => {
  it('filters catalogue rows and opens the editable permission form', async () => {
    vi.stubGlobal('fetch', vi.fn((url: string) => {
      if (url.endsWith('/authorization/permissions')) return Promise.resolve(json({ data: [permission] }))
      if (url.includes('/approvals')) return Promise.resolve(json([]))

      return Promise.resolve(json(page()))
    }))
    render(<LivePermissionsApp />)
    expect(await screen.findByText('View users')).toBeInTheDocument()
    await userEvent.click(screen.getByRole('button', { name: 'Edit' }))
    expect(screen.getByLabelText('Name')).toHaveValue('View users')
    expect(screen.getByRole('heading', { name: /Edit View users/ })).toBeInTheDocument()
  })

  it('keeps catalogue decisions disabled for an ineligible reviewer', async () => {
    vi.stubGlobal('fetch', vi.fn((url: string) => {
      if (url.includes('/permissions/catalogue')) return Promise.resolve(json({ data: [] }))
      if (url.includes('/approvals')) return Promise.resolve(json([{ id: 'req-1', payload: { name: 'View users', active: false, assignable: true, expected_version: 3, reason: 'Retire permission', stages: [], expiry_minutes: null }, requester_id: 'u-1', stage: 0, can_decide: false, expires_at: null }]))

      return Promise.resolve(json(page()))
    }))
    render(<LivePermissionsApp />)
    expect((await screen.findAllByText('View users')).length).toBeGreaterThan(0)
    expect(screen.getAllByRole('button', { name: 'Approve' }).every(button => button.hasAttribute('disabled'))).toBe(true)
    expect(screen.getAllByRole('button', { name: 'Reject' }).every(button => button.hasAttribute('disabled'))).toBe(true)
  })

  it('submits an availability change with a reason for independent approval', async () => {
    const fetchMock = vi.fn((url: string, init?: RequestInit) => {
      if (init?.method === 'POST' && url.endsWith('/csrf')) return Promise.resolve(json({ token: 'csrf' }))
      if (init?.method === 'PUT') return Promise.resolve(json({ status: 'pending' }))
      if (url.endsWith('/authorization/permissions')) return Promise.resolve(json({ data: [permission] }))
      if (url.includes('/approvals')) return Promise.resolve(json([]))

      return Promise.resolve(json(page()))
    })

    vi.stubGlobal('fetch', fetchMock)
    render(<LivePermissionsApp />)
    expect(await screen.findByText('View users')).toBeInTheDocument()

    await userEvent.click(screen.getByRole('button', { name: 'Edit' }))
    const editor = screen.getByRole('heading', { name: /Edit View users/ }).closest('form')!

    await userEvent.click(within(editor).getByRole('checkbox', { name: 'Assignable' }))
    await userEvent.type(within(editor).getByLabelText(/^Reason/), 'Retire assignable flag')
    await userEvent.click(within(editor).getByRole('button', { name: 'Submit change' }))

    await waitFor(() => expect(screen.getAllByRole('status').some(node => node.textContent === 'Request submitted. No catalogue change applied until approved.')).toBe(true))
    const put = fetchMock.mock.calls.find(([, init]) => (init as RequestInit | undefined)?.method === 'PUT') as unknown as [string, RequestInit]

    expect(put[0]).toContain('authorization/permissions/users.view')
    expect(JSON.parse(String(put[1].body))).toMatchObject({ active: true, assignable: false, expected_version: 3, reason: 'Retire assignable flag' })
  })

  it('records an eligible catalogue approval decision', async () => {
    const fetchMock = vi.fn((url: string, init?: RequestInit) => {
      if (init?.method === 'POST' && url.endsWith('/csrf')) return Promise.resolve(json({ token: 'csrf' }))
      if (init?.method === 'POST' && url.endsWith('/decision')) return Promise.resolve(json({ status: 'approved' }))
      if (url.endsWith('/authorization/permissions')) return Promise.resolve(json({ data: [permission] }))
      if (url.includes('/approvals')) return Promise.resolve(json([{ id: 'req-1', payload: { name: 'View users', active: false, assignable: true, expected_version: 3, reason: 'Retire permission', stages: [], expiry_minutes: null }, requester_id: 'u-2', stage: 0, can_decide: true, expires_at: null }]))

      return Promise.resolve(json(page()))
    })

    vi.stubGlobal('fetch', fetchMock)
    render(<LivePermissionsApp />)
    await userEvent.click((await screen.findAllByRole('button', { name: 'Approve' }))[0])

    await waitFor(() => expect(screen.getAllByRole('status').some(node => node.textContent === 'Request approved.')).toBe(true))
    const [decisionUrl, decisionRequest] = fetchMock.mock.calls.find(([url, init]) => (init as RequestInit | undefined)?.method === 'POST' && String(url).endsWith('/decision')) as unknown as [string, RequestInit]

    expect(decisionUrl).toContain('authorization/permissions/approvals/req-1/decision')
    expect(JSON.parse(String(decisionRequest.body))).toMatchObject({ decision: 'approve' })
  })
})
