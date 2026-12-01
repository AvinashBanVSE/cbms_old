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

  it('submits provider account provisioning and reports the created user code', async () => {
    const fetchMock = vi.fn((url: string, init?: RequestInit) => {
      if (init?.method === 'POST' && url.includes('/csrf')) return Promise.resolve(json({ token: 'csrf' }))
      if (init?.method === 'POST') return Promise.resolve(json({ user_code: 'AA0009', delivery: 'sent' }))
      if (url.includes('/users?')) return Promise.resolve(json(page([])))
      if (url.includes('/permissions')) return Promise.resolve(json({ data: ['users.view'], labels: { 'users.view': 'View users' }, inactive: [], removable: ['users.view'], can_execute: true }))
      if (url.includes('/provisioning-approvals')) return Promise.resolve(json([]))
      if (url.includes('access-action-targets/account_provision')) return Promise.resolve(json(page([{ id: 'provider-1', professional_name: 'Provider Org', kind: 'Sub-Portal', tenant_id: null, can_execute: true }])))

      return Promise.resolve(json(page([])))
    })

    vi.stubGlobal('fetch', fetchMock)
    render(<AccessOperations />)

    await userEvent.selectOptions(screen.getByRole('combobox', { name: 'Operation' }), 'account_provision')
    await waitFor(() => expect(screen.getByRole('option', { name: /Provider Org/ })).toBeInTheDocument())
    await userEvent.selectOptions(screen.getByRole('combobox', { name: 'Business entity' }), 'provider-1')
    await userEvent.click(await screen.findByRole('button', { name: 'Load operation' }))
    await userEvent.type(await screen.findByLabelText('Account email'), 'new-user@example.test')
    await userEvent.click(await screen.findByLabelText('View users'))
    await userEvent.click(screen.getByRole('button', { name: 'Submit operation' }))

    expect(await screen.findByRole('status')).toHaveTextContent('Account created: AA0009. Setup delivery sent.')
    const [, request] = fetchMock.mock.calls.find(([, init]) => (init as RequestInit | undefined)?.method === 'POST' && !String(fetchMock.mock.calls[0]?.[0]).includes('/csrf')) as unknown as [string, RequestInit]

    expect(JSON.parse(String(request.body))).toMatchObject({
      email: 'new-user@example.test',
      permission: 'users.view'
    })
  })

  it('approves a pending provider provisioning request through the independent decision path', async () => {
    const fetchMock = vi.fn((url: string, init?: RequestInit) => {
      if (init?.method === 'POST' && url.includes('/csrf')) return Promise.resolve(json({ token: 'csrf' }))
      if (init?.method === 'POST' && url.endsWith('/decision')) return Promise.resolve(json({ status: 'approved', associated: true, in_scope: true, actions: ['users.view'] }))
      if (url.includes('/provisioning-approvals')) return Promise.resolve(json([{
        id: 'approval-1',
        status: 'pending',
        stage: 0,
        can_decide: true,
        requester_id: 'reviewer-1',
        expires_at: null,
        payload: { reason: 'New provider account', plan: { business_id: 'provider-1', tenant_id: null, email: 'new-user@example.test', actions: ['users.view'], mode: 'temporary_password' } }
      }]))
      if (url.includes('/permissions')) return Promise.resolve(json({ data: ['users.view'], labels: { 'users.view': 'View users' }, inactive: [], removable: ['users.view'], can_execute: true }))
      if (url.includes('access-action-targets/account_provision')) return Promise.resolve(json(page([{ id: 'provider-1', professional_name: 'Provider Org', kind: 'Sub-Portal', tenant_id: null, can_execute: true }])))

      return Promise.resolve(json(page([])))
    })

    vi.stubGlobal('fetch', fetchMock)
    render(<AccessOperations />)

    await userEvent.selectOptions(screen.getByRole('combobox', { name: 'Operation' }), 'account_provision')
    await waitFor(() => expect(screen.getByRole('option', { name: /Provider Org/ })).toBeInTheDocument())
    await userEvent.selectOptions(screen.getByRole('combobox', { name: 'Business entity' }), 'provider-1')
    await userEvent.click(await screen.findByRole('button', { name: 'Load operation' }))

    expect(await screen.findByText('New provider account')).toBeInTheDocument()
    await userEvent.click(screen.getAllByRole('button', { name: 'Approve' })[0])

    expect(await screen.findByRole('status')).toHaveTextContent('Request approved.')
    const [decisionUrl, decisionRequest] = fetchMock.mock.calls.find(([url]) => String(url).endsWith('/decision')) as unknown as [string, RequestInit]

    expect(decisionUrl).toContain('provisioning-approvals')
    expect(decisionUrl).toContain('approval-1/decision')
    expect(JSON.parse(String(decisionRequest.body))).toMatchObject({ decision: 'approve' })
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

  it('submits Organization account provisioning without entering any reissue user code (form-isolation regression)', async () => {
    // Guards the corrected defect: the reissue control lives in its own <form>, so its
    // required "User code" field must never gate provisioning submission via native validation.
    const provisionCalls: unknown[][] = []

    const fetchMock = vi.fn((url: string, init?: RequestInit) => {
      if (init?.method === 'POST' && url.includes('/csrf')) return Promise.resolve(json({ token: 'csrf' }))

      if (init?.method === 'POST') {
        provisionCalls.push([url, init])

        return Promise.resolve(json({ user_code: 'AA0009', delivery: 'sent' }))
      }

      if (url.includes('/users?')) return Promise.resolve(json(page([])))
      if (url.includes('/permissions')) return Promise.resolve(json({ data: ['users.view'], labels: { 'users.view': 'View users' }, inactive: [], removable: ['users.view'], can_execute: true }))
      if (url.includes('/credential-policy')) return Promise.resolve(json({ mode: 'temporary_password' }))
      if (url.includes('access-action-targets/account_provision')) return Promise.resolve(json(page([{ id: 'org-1', professional_name: 'Member Org', kind: 'Organization', tenant_id: 'tenant-1', can_execute: true }])))

      return Promise.resolve(json(page([])))
    })

    vi.stubGlobal('fetch', fetchMock)
    render(<AccessOperations />)

    await userEvent.selectOptions(screen.getByRole('combobox', { name: 'Operation' }), 'account_provision')
    await waitFor(() => expect(screen.getByRole('option', { name: /Member Org/ })).toBeInTheDocument())
    await userEvent.selectOptions(screen.getByRole('combobox', { name: 'Business entity' }), 'org-1')
    await userEvent.click(await screen.findByRole('button', { name: 'Load operation' }))
    await userEvent.type(await screen.findByLabelText('Account email'), 'new-user@example.test')
    await userEvent.click(await screen.findByLabelText('View users'))

    // The reissue form renders for Organization provisioning but its required field is left empty.
    expect(screen.getByRole('button', { name: 'Reissue setup credentials' })).toBeDisabled()
    await userEvent.click(screen.getByRole('button', { name: 'Submit operation' }))

    // Provisioning must reach the create endpoint despite the untouched required reissue field.
    await waitFor(() => expect(screen.getByRole('status')).toHaveTextContent('Account created: AA0009. Setup delivery sent.'))
    expect(provisionCalls).toHaveLength(1)
    expect(String(provisionCalls[0]?.[0])).toContain('/organization-users')
  })

  it('does not submit provisioning when only the reissue form is submitted', async () => {
    // Guards the corrected defect in the opposite direction: a reissue submission must never
    // create another account. The reissue form posts to the reissue endpoint only.
    const provisionCalls: unknown[][] = []
    const reissueCalls: unknown[][] = []

    const fetchMock = vi.fn((url: string, init?: RequestInit) => {
      if (init?.method === 'POST' && url.includes('/csrf')) return Promise.resolve(json({ token: 'csrf' }))

      if (init?.method === 'POST') {
        if (String(url).includes('/reissue')) { reissueCalls.push([url, init]);

 return Promise.resolve(json({ delivery: 'sent' })) }

        provisionCalls.push([url, init])

        return Promise.resolve(json({ user_code: 'AA0009', delivery: 'sent' }))
      }

      if (url.includes('/users?')) return Promise.resolve(json(page([{ code: 'AA0002' }])))
      if (url.includes('/permissions')) return Promise.resolve(json({ data: ['users.view'], labels: { 'users.view': 'View users' }, inactive: [], removable: ['users.view'], can_execute: true }))
      if (url.includes('/credential-policy')) return Promise.resolve(json({ mode: 'temporary_password' }))
      if (url.includes('access-action-targets/account_provision')) return Promise.resolve(json(page([{ id: 'org-1', professional_name: 'Member Org', kind: 'Organization', tenant_id: 'tenant-1', can_execute: true }])))

      return Promise.resolve(json(page([])))
    })

    vi.stubGlobal('fetch', fetchMock)
    render(<AccessOperations />)

    await userEvent.selectOptions(screen.getByRole('combobox', { name: 'Operation' }), 'account_provision')
    await waitFor(() => expect(screen.getByRole('option', { name: /Member Org/ })).toBeInTheDocument())
    await userEvent.selectOptions(screen.getByRole('combobox', { name: 'Business entity' }), 'org-1')
    await userEvent.click(await screen.findByRole('button', { name: 'Load operation' }))

    await userEvent.type(await screen.findByPlaceholderText('User code'), 'AA0002')
    await userEvent.click(await screen.findByRole('button', { name: 'Reissue setup credentials' }))

    await waitFor(() => expect(screen.getByRole('status')).toHaveTextContent('Credential reissue sent by Email.'))
    expect(reissueCalls).toHaveLength(1)
    expect(provisionCalls).toHaveLength(0)
    const [reissueUrl, reissueRequest] = reissueCalls[0] as unknown as [string, RequestInit]

    expect(reissueUrl).toContain('/reissue')
    expect(JSON.parse(String(reissueRequest.body))).toEqual({ code: 'AA0002' })
  })

  it('revokes an unexpired delegation through the independent revocation path', async () => {
    const fetchMock = vi.fn((url: string, init?: RequestInit) => {
      if (init?.method === 'POST' && url.includes('/csrf')) return Promise.resolve(json({ token: 'csrf' }))
      if (init?.method === 'POST') return Promise.resolve(json({ status: 'revoked' }))
      if (url.includes('/permissions')) return Promise.resolve(json({ data: ['users.view'], labels: { 'users.view': 'View users' }, inactive: [], can_execute: true }))
      if (url.includes('access-delegations?')) return Promise.resolve(json(page([{ id: 'del-1', code: 'AA0002', allowed_actions: ['users.view'], inactive_actions: [], starts_at: '2026-01-01', ends_at: '2026-12-31' }])))
      if (url.includes('access-action-targets/delegate_access') && !url.includes('/users')) return Promise.resolve(json(page([entity])))

      return Promise.resolve(json(page([])))
    })

    vi.stubGlobal('fetch', fetchMock)
    render(<AccessOperations />)

    await userEvent.selectOptions(screen.getByRole('combobox', { name: 'Operation' }), 'delegate_access')
    await waitFor(() => expect(screen.getByRole('option', { name: /Alpha Org/ })).toBeInTheDocument())
    await userEvent.selectOptions(screen.getByRole('combobox', { name: 'Business entity' }), 'biz-1')
    await userEvent.click(await screen.findByRole('button', { name: 'Load operation' }))

    expect(await screen.findByText('Unexpired delegations')).toBeInTheDocument()
    expect(screen.getByText('Recipient: AA0002')).toBeInTheDocument()
    await userEvent.click(screen.getByRole('button', { name: 'Select for revocation' }))
    await userEvent.type(screen.getByLabelText('Revocation reason'), 'Delegation no longer required')
    await userEvent.click(screen.getByRole('button', { name: 'Revoke delegation' }))

    await waitFor(() => expect(screen.getByRole('status')).toHaveTextContent('Delegation revoked.'))
    const [revokeUrl, request] = fetchMock.mock.calls.find(([url, init]) => String(url).endsWith('/revoke') && (init as RequestInit | undefined)?.method === 'POST') as unknown as [string, RequestInit]

    expect(revokeUrl).toBeTruthy()
    expect(JSON.parse(String(request.body))).toEqual({ reason: 'Delegation no longer required' })
  })
})
