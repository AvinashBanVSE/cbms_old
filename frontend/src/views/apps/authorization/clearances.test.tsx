import { render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { describe, expect, it, vi } from 'vitest'

import { LiveClearancesApp } from './clearances'

function json(value: unknown, ok = true, status = 200) {
  return { ok, status, json: vi.fn().mockResolvedValue(value) }
}

const entity = { id: 'biz-1', professional_name: 'Alpha Org', kind: 'Organization', can_execute: true }

describe('LiveClearancesApp', () => {
  it('requests clearance only after selecting an eligible target and reason', async () => {
    const fetchMock = vi.fn((url: string, init?: RequestInit) => {
      if (init?.method === 'POST') return Promise.resolve(json({ status: 'pending' }))
      if (url.includes('clearance-businesses?source=user')) return Promise.resolve(json({ data: [entity], next_page_url: null, prev_page_url: null }))
      if (url.includes('/candidates')) return Promise.resolve(json({ data: [{ id: 'u-1', label: 'AA0001' }], next_page_url: null, prev_page_url: null }))
      if (url.includes('/grants')) return Promise.resolve(json({ data: [], next_page_url: null, prev_page_url: null }))
      if (url.includes('/approvals')) return Promise.resolve(json({ data: [] }))

      return Promise.resolve(json({ data: [] }))
    })

    vi.stubGlobal('fetch', fetchMock)
    render(<LiveClearancesApp />)

    await userEvent.selectOptions(await screen.findByRole('combobox', { name: 'Business entity' }), 'biz-1')
    await userEvent.type(screen.getByLabelText('Find user code'), 'AA0001')
    await userEvent.selectOptions(await screen.findByRole('combobox', { name: 'Eligible target' }), 'u-1')
    await userEvent.type(screen.getByLabelText('Reason'), 'Sensitive review')
    await userEvent.click(screen.getByRole('button', { name: 'Request clearance' }))

    await waitFor(() => expect(screen.getByRole('status')).toHaveTextContent(/submitted|pending/i))
    expect(fetchMock.mock.calls.some(([url, init]) => String(url).includes('/requests') && (init as RequestInit)?.method === 'POST')).toBe(true)
  })

  it('keeps approval decisions disabled for an ineligible reviewer', async () => {
    vi.stubGlobal('fetch', vi.fn((url: string) => {
      if (url.includes('clearance-businesses?source=user')) return Promise.resolve(json({ data: [entity], next_page_url: null, prev_page_url: null }))
      if (url.includes('/approvals')) return Promise.resolve(json({ data: [{ id: 'req-1', target_label: 'AA0001', requester_code: 'AA0002', beneficiary_codes: ['AA0001'], reason: 'Sensitive review', stage: 0, stage_count: 1, expires_at: null, can_decide: false }] }))

      return Promise.resolve(json({ data: [] }))
    }))
    render(<LiveClearancesApp />)
    await userEvent.selectOptions(await screen.findByRole('combobox', { name: 'Business entity' }), 'biz-1')
    expect(await screen.findByText('AA0001 · Sensitive clearance')).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Approve' })).toBeDisabled()
    expect(screen.getByText(/not an eligible reviewer/i)).toBeInTheDocument()
  })
})

  it('revokes an existing clearance grant with a reason and confirms success', async () => {
    const fetchMock = vi.fn((url: string, init?: RequestInit) => {
      if (init?.method === 'DELETE') return Promise.resolve(json({ revoked: true }))
      if (url.includes('clearance-businesses?source=user')) return Promise.resolve(json({ data: [entity], next_page_url: null, prev_page_url: null }))
      if (url.includes('/candidates')) return Promise.resolve(json({ data: [], next_page_url: null, prev_page_url: null }))
      if (url.includes('/grants')) return Promise.resolve(json({ data: [{ id: 'g-1', label: 'AA0001', classification: 'sensitive' }], next_page_url: null, prev_page_url: null }))
      if (url.includes('/approvals')) return Promise.resolve(json({ data: [] }))

      return Promise.resolve(json({ data: [] }))
    })

    vi.stubGlobal('fetch', fetchMock)
    render(<LiveClearancesApp />)

    await userEvent.selectOptions(await screen.findByRole('combobox', { name: 'Business entity' }), 'biz-1')
    await userEvent.click(await screen.findByRole('button', { name: 'Revoke grant' }))
    await userEvent.type(screen.getByLabelText('Revocation reason'), 'Clearance no longer required')
    await userEvent.click(screen.getByRole('button', { name: 'Confirm revocation' }))

    await waitFor(() => expect(screen.getByRole('status')).toHaveTextContent('Clearance grant revoked.'))
    const [revokeUrl, request] = fetchMock.mock.calls.find(([, init]) => (init as RequestInit | undefined)?.method === 'DELETE') as [string, RequestInit]

    expect(revokeUrl).toContain('/clearances/user/g-1')
    expect(JSON.parse(String(request.body))).toEqual({ reason: 'Clearance no longer required' })
  })

  it('flags an unexpected revoke response instead of reporting success', async () => {
    vi.stubGlobal('fetch', vi.fn((url: string, init?: RequestInit) => {
      if (init?.method === 'DELETE') return Promise.resolve(json({ revoked: false }))
      if (url.includes('clearance-businesses?source=user')) return Promise.resolve(json({ data: [entity], next_page_url: null, prev_page_url: null }))
      if (url.includes('/candidates')) return Promise.resolve(json({ data: [], next_page_url: null, prev_page_url: null }))
      if (url.includes('/grants')) return Promise.resolve(json({ data: [{ id: 'g-1', label: 'AA0001', classification: 'normal' }], next_page_url: null, prev_page_url: null }))
      if (url.includes('/approvals')) return Promise.resolve(json({ data: [] }))

      return Promise.resolve(json({ data: [] }))
    }))
    render(<LiveClearancesApp />)

    await userEvent.selectOptions(await screen.findByRole('combobox', { name: 'Business entity' }), 'biz-1')
    await userEvent.click(await screen.findByRole('button', { name: 'Revoke grant' }))
    await userEvent.type(screen.getByLabelText('Revocation reason'), 'Clearance no longer required')
    await userEvent.click(screen.getByRole('button', { name: 'Confirm revocation' }))

    await waitFor(() => expect(screen.getByRole('status')).toHaveTextContent('Unexpected response. Refresh before retrying.'))
  })
