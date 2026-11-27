import { render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { describe, expect, it, vi } from 'vitest'

import { RoleApprovalsApp } from './role-approvals'

function json(value: unknown, ok = true, status = 200) {
  return { ok, status, json: vi.fn().mockResolvedValue(value) }
}

const entity = { id: 'biz-1', professional_name: 'Alpha Org', kind: 'Organization' }
const row = { id: 'role-change-1', role_name: 'Manager', user_code: 'AA0001', requester_code: 'AA0002', stage: 0, stages: [{}], operation: 'assign' as const, reason: 'Grant manager role', can_decide: true, permission_labels: {}, edit_payload: null }

describe('RoleApprovalsApp', () => {
  it('renders a pending role assignment and posts approval', async () => {
    const fetchMock = vi.fn((url: string, init?: RequestInit) => {
      if (init?.method === 'POST' && url.includes('/csrf')) return Promise.resolve(json({ token: 'csrf' }))
      if (init?.method === 'POST') return Promise.resolve(json({ status: 'approved' }))
      if (url.includes('authorization/entities')) return Promise.resolve(json({ data: [entity], next_page_url: null, prev_page_url: null }))
      if (url.includes('/roles/approvals')) return Promise.resolve(json({ data: [row], next_page_url: null, prev_page_url: null }))

      return Promise.resolve(json({ data: [] }))
    })

    vi.stubGlobal('fetch', fetchMock)
    render(<RoleApprovalsApp />)

    await waitFor(() => expect(screen.getByRole('option', { name: /Alpha Org/ })).toBeInTheDocument())
    await userEvent.selectOptions(screen.getByRole('combobox', { name: 'Business entity' }), 'biz-1')
    expect(await screen.findByText(/Manager · Assignment/)).toBeInTheDocument()
    await userEvent.click(screen.getByRole('button', { name: 'Approve' }))
    await waitFor(() => expect(screen.getByRole('status')).toHaveTextContent('Request approved.'))
    expect(fetchMock.mock.calls.some(([url, init]) => String(url).includes('/decision') && (init as RequestInit)?.method === 'POST')).toBe(true)
  })

  it('disables decisions for a reviewer who is not eligible', async () => {
    vi.stubGlobal('fetch', vi.fn((url: string) => {
      if (url.includes('authorization/entities')) return Promise.resolve(json({ data: [entity], next_page_url: null, prev_page_url: null }))
      if (url.includes('/roles/approvals')) return Promise.resolve(json({ data: [{ ...row, can_decide: false }], next_page_url: null, prev_page_url: null }))

      return Promise.resolve(json({ data: [] }))
    }))
    render(<RoleApprovalsApp />)
    await userEvent.selectOptions(await screen.findByRole('combobox', { name: 'Business entity' }), 'biz-1')
    expect(await screen.findByText(/Manager · Assignment/)).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Approve' })).toBeDisabled()
  })
})
