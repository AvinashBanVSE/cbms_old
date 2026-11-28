import { render, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { describe, expect, it, vi } from 'vitest'

import { LivePermissionsApp, LocalApprovalPolicies } from './permissions'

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

  describe('configuration approvals', () => {
    it('submits an eligible operation decision through the approval-result contract', async () => {
      const fetchMock = vi.fn((url: string, init?: RequestInit) => {
        if (init?.method === 'POST' && url.endsWith('/csrf')) return Promise.resolve(json({ token: 'csrf' }))
        if (init?.method === 'POST' && url.endsWith('/decision')) return Promise.resolve(json({ status: 'approved' }))
        if (url.includes('configuration-targets')) return Promise.resolve(json(page([{ id: 'biz-1', professional_name: 'Shop', kind: 'Organization', can_execute: true }])))
        if (url.includes('configuration-requests')) return Promise.resolve(json([{ id: 'cfg-1', stage: 0, can_decide: true, expires_at: null, summary: { Change: 'Enable activity feed' } }]))

        return Promise.resolve(json(page()))
      })

      vi.stubGlobal('fetch', fetchMock)
      render(<LocalApprovalPolicies />)
      const section = (await screen.findByText('Operation approval requests')).closest('section')!

      await userEvent.selectOptions(within(section).getByRole('combobox', { name: 'Operation' }), 'notification_configuration_change')
      await userEvent.type(within(section).getByPlaceholderText('Search business name'), 'Shop')
      await waitFor(() => expect(within(section).getByRole('option', { name: /Shop/ })).toBeInTheDocument())
      await userEvent.selectOptions(within(section).getByRole('combobox', { name: 'Business entity' }), 'biz-1')

      await waitFor(() => expect(within(section).getByRole('button', { name: 'Approve' })).toBeInTheDocument())
      await userEvent.click(screen.getByRole('button', { name: 'Approve' }))

      await waitFor(() => expect(screen.getAllByRole('status').some(node => node.textContent === 'Request approved.')).toBe(true))
      const [decisionUrl] = fetchMock.mock.calls.find(([url, init]) => (init as RequestInit | undefined)?.method === 'POST' && String(url).endsWith('/decision')) as unknown as [string, RequestInit]

      expect(decisionUrl).toContain('authorization/configuration-requests/biz-1/notification_configuration_change/cfg-1/decision')
    })

    it('renders the read-only warning for an ineligible configuration reviewer', async () => {
      vi.stubGlobal('fetch', vi.fn((url: string) => {
        if (url.includes('configuration-targets')) return Promise.resolve(json(page([{ id: 'biz-1', professional_name: 'Shop', kind: 'Organization', can_execute: false }])))
        if (url.includes('configuration-requests')) return Promise.resolve(json([{ id: 'cfg-2', stage: 0, can_decide: false, expires_at: null, summary: { Change: 'Disable module' } }]))

        return Promise.resolve(json(page()))
      }))

      render(<LocalApprovalPolicies />)
      const section = (await screen.findByText('Operation approval requests')).closest('section')!

      await userEvent.selectOptions(within(section).getByRole('combobox', { name: 'Operation' }), 'module_availability_change')
      await userEvent.type(within(section).getByPlaceholderText('Search business name'), 'Shop')
      await waitFor(() => expect(within(section).getByRole('option', { name: /Shop/ })).toBeInTheDocument())
      await userEvent.selectOptions(within(section).getByRole('combobox', { name: 'Business entity' }), 'biz-1')

      expect(await within(section).findByText('Read only. You are not an eligible reviewer for this stage.')).toBeInTheDocument()
    })

    it('submits an account recovery request for a Sub-Portal', async () => {
      const fetchMock = vi.fn((url: string, init?: RequestInit) => {
        if (init?.method === 'POST' && url.endsWith('/csrf')) return Promise.resolve(json({ token: 'csrf' }))
        if (init?.method === 'POST' && url.endsWith('/recover')) return Promise.resolve(json({ delivery: 'sent' }))
        if (url.includes('configuration-targets')) return Promise.resolve(json(page([{ id: 'prov-1', professional_name: 'Provider Org', kind: 'Sub-Portal', tenant_id: null, can_execute: true }])))
        if (url.includes('configuration-requests')) return Promise.resolve(json([]))

        return Promise.resolve(json(page()))
      })

      vi.stubGlobal('fetch', fetchMock)
      render(<LocalApprovalPolicies />)
      const section = (await screen.findByText('Operation approval requests')).closest('section')!

      await userEvent.selectOptions(within(section).getByRole('combobox', { name: 'Operation' }), 'account_recovery')
      await userEvent.type(within(section).getByPlaceholderText('Search business name'), 'Provider')
      await waitFor(() => expect(within(section).getByRole('option', { name: /Provider Org/ })).toBeInTheDocument())
      await userEvent.selectOptions(within(section).getByRole('combobox', { name: 'Business entity' }), 'prov-1')

      const form = (await within(section).findByText('Initiate account recovery')).closest('form')!

      await userEvent.type(within(form).getByLabelText('User code'), 'AA0007')
      await userEvent.type(within(form).getByLabelText('Reason'), 'Owner lost authenticator')
      await userEvent.click(within(form).getByRole('button', { name: 'Request recovery' }))

      await waitFor(() => expect(screen.getAllByRole('status').some(node => node.textContent === 'Recovery initiated. Credentials sent.')).toBe(true))
      const [recoverUrl] = fetchMock.mock.calls.find(([url, init]) => (init as RequestInit | undefined)?.method === 'POST' && String(url).endsWith('/recover')) as unknown as [string, RequestInit]

      expect(recoverUrl).toContain('providers/prov-1/users/recover')
    })

    it('submits a catalogue expansion policy change with confirmed risk', async () => {
      const fetchMock = vi.fn((url: string, init?: RequestInit) => {
        if (init?.method === 'POST' && url.endsWith('/csrf')) return Promise.resolve(json({ token: 'csrf' }))
        if (init?.method === 'PUT') return Promise.resolve(json({ status: 'pending' }))
        if (url.endsWith('/authorization/permissions')) return Promise.resolve(json({ data: [] }))
        if (url.endsWith('/approvals')) return Promise.resolve(json([]))
        if (url.includes('/policy')) return Promise.resolve(json({ version: 2, stages: [{ required: 2, reviewers: ['UA0001'], reviewer_roles: [] }], expiry_minutes: null }))

        return Promise.resolve(json(page()))
      })

      vi.stubGlobal('fetch', fetchMock)
      render(<LivePermissionsApp />)

      await userEvent.click((await screen.findAllByRole('button', { name: 'Open policy editor' }))[0])
      const editor = (await screen.findByText('I understand and confirm the security implications.')).closest('form')!

      await userEvent.type(within(editor).getByLabelText(/^Reason/), 'Raise stage quorum to two independent reviewers')
      await userEvent.click(within(editor).getByRole('checkbox', { name: /I understand and confirm/ }))
      await userEvent.click(within(editor).getByRole('button', { name: 'Submit policy change' }))

      await waitFor(() => expect(screen.getAllByRole('status').some(node => node.textContent === 'Policy change submitted. The existing policy remains in force until approved.')).toBe(true))
      const put = fetchMock.mock.calls.find(([, init]) => (init as RequestInit | undefined)?.method === 'PUT') as unknown as [string, RequestInit]

      expect(put[0]).toContain('authorization/permissions/policy')
      expect(JSON.parse(String(put[1].body))).toMatchObject({ expected_version: 2, risk_confirmed: true, reason: 'Raise stage quorum to two independent reviewers' })
    })
  })
})

  it('surfaces a controlled malformed-response error and blocks approval when the queue returns a non-array payload', async () => {
    const errorSpy = vi.spyOn(console, 'error').mockImplementation(() => {})

    vi.stubGlobal('fetch', vi.fn((url: string) => {
      if (url.includes('configuration-targets')) return Promise.resolve(json(page([{ id: 'biz-1', professional_name: 'Shop', kind: 'Organization', can_execute: true }])))

      // Malformed: the operation queue contract is an array, but a non-array object is returned.
      if (url.includes('configuration-requests')) return Promise.resolve(json({ data: { id: 'cfg-x' }, next_page_url: null, prev_page_url: null }))

      return Promise.resolve(json(page()))
    }))

    render(<LocalApprovalPolicies />)
    const section = (await screen.findByText('Operation approval requests')).closest('section')!

    await userEvent.selectOptions(within(section).getByRole('combobox', { name: 'Operation' }), 'module_availability_change')
    await userEvent.type(within(section).getByPlaceholderText('Search business name'), 'Shop')
    await waitFor(() => expect(within(section).getByRole('option', { name: /Shop/ })).toBeInTheDocument())
    await userEvent.selectOptions(within(section).getByRole('combobox', { name: 'Business entity' }), 'biz-1')

    // A malformed success payload must surface a controlled error, never a misleading empty-success.
    expect(await screen.findByRole('alert')).toHaveTextContent('Malformed response received.')
    expect(screen.queryByRole('button', { name: 'Approve' })).toBeNull()
    errorSpy.mockRestore()
  })
