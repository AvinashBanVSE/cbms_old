import { render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { describe, expect, it, vi } from 'vitest'

import { AccessOperations } from './access-operations'

function json(value: unknown, ok = true, status = 200) {
  return { ok, status, json: vi.fn().mockResolvedValue(value) }
}

const entity = { id: 'biz-1', professional_name: 'Alpha Org', kind: 'Organization', tenant_id: 'tenant-1', can_execute: true }

function page(data: unknown[]) {
  return { data, next_page_url: null, prev_page_url: null }
}

describe('AccessOperations', () => {
  it('loads a direct-access operation and submits the selected access state', async () => {
    const fetchMock = vi.fn((url: string, init?: RequestInit) => {
      if (init?.method === 'POST' && url.includes('/csrf')) return Promise.resolve(json({ token: 'csrf' }))
      if (init?.method === 'POST') return Promise.resolve(json({ status: 'approved', associated: true, in_scope: true, actions: ['users.view'] }))
      if (url.includes('/approvals')) return Promise.resolve(json([]))
      if (url.includes('/users?')) return Promise.resolve(json(page([{ code: 'AA0001' }])))
      if (url.includes('/permissions')) return Promise.resolve(json({ data: ['users.view'], labels: { 'users.view': 'View users' }, inactive: [], scope_editable: true, can_execute: true }))
      if (url.includes('access-action-targets/direct_access')) return Promise.resolve(json(page([entity])))
      if (url.includes('business-access')) return Promise.resolve(json({ associated: false, in_scope: false, actions: [] }))

      return Promise.resolve(json(page([])))
    })

    vi.stubGlobal('fetch', fetchMock)
    render(<AccessOperations />)

    await userEvent.selectOptions(screen.getByRole('combobox', { name: 'Operation' }), 'direct_access')
    await waitFor(() => expect(screen.getByRole('option', { name: /Alpha Org/ })).toBeInTheDocument())
    await userEvent.selectOptions(screen.getByRole('combobox', { name: 'Business entity' }), 'biz-1')
    await userEvent.type(await screen.findByLabelText('Search user code'), 'AA0001')
    await waitFor(() => expect(screen.getByRole('option', { name: 'AA0001' })).toBeInTheDocument())
    await userEvent.selectOptions(screen.getByRole('combobox', { name: 'Choose user code' }), 'AA0001')
    await userEvent.click(screen.getByRole('button', { name: 'Load operation' }))

    expect(await screen.findByText('Current access')).toBeInTheDocument()
    await userEvent.click(screen.getByLabelText('Associated'))
    await userEvent.click(screen.getByRole('button', { name: 'Submit operation' }))

    await waitFor(() => expect(screen.getByRole('status')).toHaveTextContent('Direct access updated.'))
    const request = fetchMock.mock.calls.find(([, init]) => (init as RequestInit | undefined)?.method === 'POST' && !String(fetchMock.mock.calls[0]?.[0]).includes('/csrf'))

    expect(request).toBeTruthy()
  })

  it('shows review-only state when the selected target cannot execute', async () => {
    vi.stubGlobal('fetch', vi.fn((url: string) => {
      if (url.includes('/users?')) return Promise.resolve(json(page([{ code: 'AA0001' }])))
      if (url.includes('/approvals')) return Promise.resolve(json([]))
      if (url.includes('/permissions')) return Promise.resolve(json({ data: ['users.view'], labels: { 'users.view': 'View users' }, inactive: [], scope_editable: true, can_execute: false }))
      if (url.includes('business-access')) return Promise.resolve(json({ associated: false, in_scope: false, actions: [] }))
      if (url.includes('access-action-targets/direct_access')) return Promise.resolve(json(page([{ ...entity, can_execute: false }])))

      return Promise.resolve(json(page([])))
    }))
    render(<AccessOperations />)
    await userEvent.selectOptions(screen.getByRole('combobox', { name: 'Operation' }), 'direct_access')
    await waitFor(() => expect(screen.getByRole('option', { name: /Alpha Org/ })).toBeInTheDocument())
    await userEvent.selectOptions(screen.getByRole('combobox', { name: 'Business entity' }), 'biz-1')
    await waitFor(() => expect(screen.getByRole('option', { name: 'AA0001' })).toBeInTheDocument())
    await userEvent.selectOptions(screen.getByRole('combobox', { name: 'Choose user code' }), 'AA0001')
    await userEvent.click(screen.getByRole('button', { name: 'Load operation' }))
    expect(await screen.findByText(/Review only/)).toBeInTheDocument()
  })
})
