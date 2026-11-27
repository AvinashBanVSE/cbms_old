import { render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { describe, expect, it, vi } from 'vitest'

import { RestrictionApprovalsApp } from './restriction-approvals'

function json(value: unknown, ok = true, status = 200) {
  return { ok, status, json: vi.fn().mockResolvedValue(value) }
}

const entity = { id: 'biz-1', professional_name: 'Alpha Org', kind: 'Organization' }
const row = { id: 'change-1', business_id: 'biz-1', user_id: 'u-1', requester_id: 'u-2', user_code: 'AA0001', requester_code: 'AA0002', action: 'users.view', permission_labels: { 'users.view': 'View users' }, operation: 'remove' as const, stage: 0, stages: [{}], can_decide: true, expires_at: null, payload: { reason: 'Remove access', expected_version: 4 } }

describe('RestrictionApprovalsApp', () => {
  it('renders a pending restriction and submits an independent approval decision', async () => {
    const fetchMock = vi.fn((url: string, init?: RequestInit) => {
      if (init?.method === 'POST' && url.includes('/csrf')) return Promise.resolve(json({ token: 'csrf' }))
      if (init?.method === 'POST') return Promise.resolve(json({ status: 'approved' }))
      if (url.includes('authorization/entities')) return Promise.resolve(json({ data: [entity], next_page_url: null, prev_page_url: null }))
      if (url.includes('/approvals')) return Promise.resolve(json({ data: [row] }))

      return Promise.resolve(json({ data: [] }))
    })

    vi.stubGlobal('fetch', fetchMock)
    render(<RestrictionApprovalsApp />)

    await waitFor(() => expect(screen.getByRole('option', { name: /Alpha Org/ })).toBeInTheDocument())
    await userEvent.selectOptions(screen.getByRole('combobox', { name: 'Business entity' }), 'biz-1')
    expect(await screen.findByText('Remove deny · View users')).toBeInTheDocument()
    await userEvent.click(screen.getByRole('button', { name: 'Approve' }))
    await waitFor(() => expect(screen.getByRole('status')).toHaveTextContent('Request approved.'))
    expect(fetchMock.mock.calls.some(([url, init]) => String(url).includes('/decision') && (init as RequestInit)?.method === 'POST')).toBe(true)
  })

  it('keeps an ineligible reviewer read-only', async () => {
    vi.stubGlobal('fetch', vi.fn((url: string) => {
      if (url.includes('authorization/entities')) return Promise.resolve(json({ data: [entity], next_page_url: null, prev_page_url: null }))
      if (url.includes('/approvals')) return Promise.resolve(json({ data: [{ ...row, can_decide: false }] }))

      return Promise.resolve(json({ data: [] }))
    }))
    render(<RestrictionApprovalsApp />)
    await userEvent.selectOptions(await screen.findByRole('combobox', { name: 'Business entity' }), 'biz-1')
    expect(await screen.findByText(/not an eligible reviewer/i)).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Approve' })).toBeDisabled()
  })
})
