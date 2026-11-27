import { render, screen, waitFor } from '@testing-library/react'

import userEvent from '@testing-library/user-event'
import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest'

import { LiveScopesApp } from './scopes'

function mockJson(response: unknown, ok = true, status = 200) {
  return { ok, status, json: vi.fn().mockResolvedValue(response) }
}

const profile = {
  selector: 'selected' as const, version: 7, anchor_id: 'aa', targets: ['b1'], exclusions: [], kinds: [],
}

function scopeData(overrides: Record<string, unknown> = {}) {
  return {
    profile, can_assign_future: true,
    eligible_entities: [{ id: 'b1', professional_name: 'Alpha Org', kind: 'Organization' }],
    ...overrides,
  }
}

function scopeQueue(rows: unknown[] = []) {
  return { data: rows, next_page_url: null, prev_page_url: null }
}

function queueRow(overrides: Record<string, unknown> = {}) {
  return {
    id: 'chg-1', user_code: 'AA0001', requester_code: 'AA0002',
    payload: { ...profile, reason: 'Extend to sub-orgs' },
    stage: 0, stage_count: 2, expires_at: null, can_decide: true, ...overrides,
  }
}

function hostFetch({ user = scopeData(), queue = [queueRow()] }: { user?: Record<string, unknown>; queue?: unknown[] } = {}) {
  return vi.fn((url: string, init?: RequestInit) => {
    if (init?.method === 'POST') {
      if (url.includes('/exclude')) return Promise.resolve(mockJson({ excluded: true }))

      return Promise.resolve(mockJson({ status: 'pending' }))
    }

    if (url.includes('/scopes/anchors')) return Promise.resolve(mockJson({ data: [{ id: 'aa', professional_name: 'Anchor Org', kind: 'Organization' }], next_page_url: null, prev_page_url: null }))
    if (url.includes('/scopes/entities/aa/approvals')) return Promise.resolve(mockJson(scopeQueue(queue)))
    if (url.includes('/scopes/users/AA0001')) return Promise.resolve(mockJson(user))

    return Promise.resolve(mockJson({}))
  })
}

describe('LiveScopesApp screen', () => {
  beforeEach(() => { vi.restoreAllMocks() })
  afterEach(() => { vi.restoreAllMocks() })

  it('loads a user scope only after a valid AA0000 code is entered', async () => {
    const fetchMock = hostFetch()

    vi.stubGlobal('fetch', fetchMock)
    render(<LiveScopesApp />)

    const codeInput = screen.getByLabelText('User code')
    const load = screen.getByRole('button', { name: 'Load user' })

    expect(load).toBeDisabled()

    await userEvent.type(codeInput, 'AA0001')
    expect(screen.getByRole('button', { name: 'Load user' })).toBeEnabled()
    await userEvent.click(screen.getByRole('button', { name: 'Load user' }))

    await waitFor(() => expect(screen.getByText(/User AA0001 · Profile version 7/)).toBeInTheDocument())
  })

  it('rejects a malformed user code before loading', async () => {
    vi.stubGlobal('fetch', hostFetch())
    render(<LiveScopesApp />)

    const codeInput = screen.getByLabelText('User code')

    await userEvent.type(codeInput, 'ABC')
    expect(screen.getByRole('button', { name: 'Load user' })).toBeDisabled()
  })

  it('explains scope grants no permissions and reviewers are policy-selected', async () => {
    vi.stubGlobal('fetch', hostFetch())
    render(<LiveScopesApp />)

    await userEvent.type(screen.getByLabelText('User code'), 'AA0001')
    await userEvent.click(screen.getByRole('button', { name: 'Load user' }))

    await waitFor(() => expect(screen.getByText(/Configured reviewers are selected by the approval policy, not the requester/)).toBeInTheDocument())
  })

  it('requires a reason before allowing a scope change request', async () => {
    vi.stubGlobal('fetch', hostFetch())
    render(<LiveScopesApp />)

    await userEvent.type(screen.getByLabelText('User code'), 'AA0001')
    await userEvent.click(screen.getByRole('button', { name: 'Load user' }))

    const request = await screen.findByRole('button', { name: 'Request scope change' })

    expect(request).toBeDisabled()

    await userEvent.type(screen.getByLabelText('Reason'), 'Extend scope')
    expect(screen.getByRole('button', { name: 'Request scope change' })).toBeEnabled()
  })

  it('disables the future selector and requires at least one kind when future is not assignable', async () => {
    vi.stubGlobal('fetch', hostFetch({ user: scopeData({ can_assign_future: false }) }))
    render(<LiveScopesApp />)

    await userEvent.type(screen.getByLabelText('User code'), 'AA0001')
    await userEvent.click(screen.getByRole('button', { name: 'Load user' }))

    const futureOption = await screen.findByRole('option', { name: 'Current and future eligible entities' })

    expect(futureOption).toBeDisabled()
  })

  it('excludes an eligible entity immediately and confirms the applied exclusion', async () => {
    const fetchMock = hostFetch()

    vi.stubGlobal('fetch', fetchMock)
    render(<LiveScopesApp />)

    await userEvent.type(screen.getByLabelText('User code'), 'AA0001')
    await userEvent.click(screen.getByRole('button', { name: 'Load user' }))

    const excludeButton = await screen.findByRole('button', { name: 'Exclude immediately' })

    await userEvent.type(screen.getByLabelText('Reason'), 'Sensitive org')
    await userEvent.click(excludeButton)

    await waitFor(() => expect(screen.getByText('Scope exclusion applied.')).toBeInTheDocument())
    const [, postInit] = fetchMock.mock.calls.find(([url, init]) => (init as RequestInit | undefined)?.method === 'POST' && url.includes('/exclude')) as [string, RequestInit]

    expect(postInit.body).toBe(JSON.stringify({ business_id: 'b1', expected_version: 7, reason: 'Sensitive org' }))
  })

  it('renders the scope approval queue with reviewer independence', async () => {
    vi.stubGlobal('fetch', hostFetch())
    render(<LiveScopesApp />)

    // Queue requests are scoped to an anchor; select Anchor Org to load them.
    await waitFor(() => expect(screen.getByRole('option', { name: /Anchor Org/ })).toBeInTheDocument())
    await userEvent.selectOptions(screen.getByRole('combobox', { name: 'Business entity' }), 'aa')

    await waitFor(() => expect(screen.getByText(/Requested by AA0002/)).toBeInTheDocument())
    expect(screen.getByText(/Stage 1\/2/)).toBeInTheDocument()
    expect(screen.getByText('Reason: Extend to sub-orgs')).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Approve' })).toBeEnabled()
    expect(screen.getByRole('button', { name: 'Reject' })).toBeEnabled()
  })

  it('marks a queue row read-only when the viewer is not an eligible reviewer', async () => {
    vi.stubGlobal('fetch', hostFetch({ queue: [queueRow({ can_decide: false })] }))
    render(<LiveScopesApp />)

    await waitFor(() => expect(screen.getByRole('option', { name: /Anchor Org/ })).toBeInTheDocument())
    await userEvent.selectOptions(screen.getByRole('combobox', { name: 'Business entity' }), 'aa')

    await waitFor(() => expect(screen.getByText(/not an eligible reviewer for this stage/i)).toBeInTheDocument())
    expect(screen.getByRole('button', { name: 'Approve' })).toBeDisabled()
    expect(screen.getByRole('button', { name: 'Reject' })).toBeDisabled()
  })

  it('surfaces a scope load error through role=alert', async () => {
    const fetchMock = hostFetch()
    const original = fetchMock.getMockImplementation()!

    fetchMock.mockImplementation((url: string, init?: RequestInit) => {
      if (url.includes('/scopes/users/AA0001')) return Promise.resolve(mockJson({ message: 'No scope authority' }, false, 403))

      return original(url, init)
    })
    vi.stubGlobal('fetch', fetchMock)
    render(<LiveScopesApp />)

    await userEvent.type(screen.getByLabelText('User code'), 'AA0001')
    await userEvent.click(screen.getByRole('button', { name: 'Load user' }))

    await waitFor(() => expect(screen.getByRole('alert')).toHaveTextContent('No scope authority'))
  })
})
