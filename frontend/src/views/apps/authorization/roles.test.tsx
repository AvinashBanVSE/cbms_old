import { render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { describe, expect, it, vi } from 'vitest'

import { LiveRolesApp } from './roles'

function json(value: unknown, ok = true, status = 200) {
  return { ok, status, json: vi.fn().mockResolvedValue(value) }
}

const entity = { id: 'biz-1', professional_name: 'Alpha Org', kind: 'Organization' }
const catalogue = { data: ['users.view'], removable: ['users.view'], can_set_grant_limits: true, labels: { 'users.view': 'View users' }, inactive: [] }

function page(data: unknown[] = []) {
  return { data, next_page_url: null, prev_page_url: null }
}

describe('LiveRolesApp', () => {
  it('creates a role using catalogue permission codes and server API', async () => {
    const fetchMock = vi.fn((url: string, init?: RequestInit) => {
      if (init?.method === 'POST') return Promise.resolve(json({ status: 'approved' }))
      if (url.includes('/authorization/entities?')) return Promise.resolve(json(page([entity])))
      if (url.endsWith('/roles/catalogue')) return Promise.resolve(json(catalogue))
      if (url.includes('/roles?')) return Promise.resolve(json(page()))

      return Promise.resolve(json(page()))
    })

    vi.stubGlobal('fetch', fetchMock)
    render(<LiveRolesApp />)

    await userEvent.selectOptions(await screen.findAllByRole('combobox', { name: 'Business entity' }).then(items => items[0]), 'biz-1')
    await userEvent.type(await screen.findByLabelText('Role name'), 'Reviewer')
    await userEvent.click(await screen.findByLabelText('View users'))
    await userEvent.click(screen.getByRole('button', { name: 'Save role' }))

    await waitFor(() => expect(screen.getAllByRole('status').some(status => status.textContent === 'Saved.')).toBe(true))
    const [, request] = fetchMock.mock.calls.find(([, init]) => (init as RequestInit | undefined)?.method === 'POST') as [string, RequestInit]

    expect(JSON.parse(String(request.body))).toMatchObject({ name: 'Reviewer', actions: ['users.view'], grant_actions: [] })
  })

  it('retains inactive permissions and prevents assignment while membership is frozen', async () => {
    const inactiveCatalogue = { ...catalogue, data: [], removable: [], inactive: ['users.view'] }

    vi.stubGlobal('fetch', vi.fn((url: string) => {
      if (url.includes('/authorization/entities?')) return Promise.resolve(json(page([entity])))
      if (url.endsWith('/roles/catalogue')) return Promise.resolve(json(inactiveCatalogue))
      if (url.includes('/roles?')) return Promise.resolve(json(page([{ id: 'role-1', name: 'Reviewer', version: 2, archived: false, actions: ['users.view'], grant_actions: [] }])))
      if (url.includes('/assignments')) return Promise.resolve(json(page([{ code: 'AA0001' }])))

      return Promise.resolve(json(page()))
    }))
    render(<LiveRolesApp />)
    await userEvent.selectOptions(await screen.findAllByRole('combobox', { name: 'Business entity' }).then(items => items[0]), 'biz-1')
    await userEvent.click(await screen.findByRole('button', { name: 'Reviewer' }))
    expect(await screen.findByText(/paused while a permission is inactive/i)).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Assign' })).toBeDisabled()
  })
})
