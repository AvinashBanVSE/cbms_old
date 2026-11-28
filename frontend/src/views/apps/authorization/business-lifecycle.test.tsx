import { render, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { describe, expect, it, vi } from 'vitest'

import { BusinessLifecycleSettings } from './business-lifecycle'

function json(value: unknown, ok = true, status = 200) {
  return { ok, status, json: vi.fn().mockResolvedValue(value) }
}

const entity = { id: 'biz-1', professional_name: 'Alpha Org', kind: 'Organization', can_execute: true, can_configure_closure: false, policy_states: [] }
const lifecycle = { state: 'Active', version: 7, allowed_transitions: ['Suspended'] }
const queue = { data: [{ id: 'request-1', request_kind: 'transition', reason: 'Planned maintenance', target_state: 'Suspended', can_decide: true, can_withdraw: false, stage: 0, expires_at: null }] }

const closureEntity = { ...entity, can_configure_closure: true, policy_states: ['Active'] }
const closurePolicy = { target_state: 'Active', version: 3, stages: [{ reviewers: ['UA0001'], reviewer_roles: ['R1'], required: 2 }], expiry_minutes: 60 }

describe('BusinessLifecycleSettings', () => {
  it('submits a versioned lifecycle transition with a reason', async () => {
    const fetchMock = vi.fn((url: string, init?: RequestInit) => {
      if (init?.method === 'POST') return Promise.resolve(json({ status: 'approved' }))
      if (url.includes('authorization/lifecycle-targets')) return Promise.resolve(json({ data: [entity], next_page_url: null, prev_page_url: null }))
      if (url.includes('/lifecycle/closure-approvals')) return Promise.resolve(json({ data: [] }))
      if (url.endsWith('/lifecycle')) return Promise.resolve(json(lifecycle))

      return Promise.resolve(json({ data: [] }))
    })

    vi.stubGlobal('fetch', fetchMock)
    render(<BusinessLifecycleSettings />)

    await userEvent.selectOptions(await screen.findByRole('combobox', { name: 'Business entity' }), 'biz-1')
    await userEvent.selectOptions(await screen.findByRole('combobox', { name: 'New status' }), 'Suspended')
    await userEvent.type(screen.getByLabelText('Reason'), 'Planned maintenance')
    await userEvent.click(screen.getByRole('button', { name: 'Submit status change' }))

    await waitFor(() => expect(screen.getByRole('status')).toHaveTextContent('Business status updated.'))
    const [, request] = fetchMock.mock.calls.find(([, init]) => (init as RequestInit | undefined)?.method === 'POST') as [string, RequestInit]

    expect(JSON.parse(String(request.body))).toMatchObject({ state: 'Suspended', expected_version: 7, reason: 'Planned maintenance' })
  })

  it('renders the transition approval policy editor and submits a configured stage', async () => {
    const fetchMock = vi.fn((url: string, init?: RequestInit) => {
      if (init?.method === 'POST' && String(url).includes('/closure-policy')) {
        return Promise.resolve(json({ status: 'pending' }))
      }

      if (init?.method === 'POST') return Promise.resolve(json({ status: 'approved' }))
      if (url.includes('authorization/lifecycle-targets')) return Promise.resolve(json({ data: [closureEntity], next_page_url: null, prev_page_url: null }))
      if (url.includes('/lifecycle/closure-policy')) return Promise.resolve(json(closurePolicy))
      if (url.includes('/lifecycle/closure-approvals')) return Promise.resolve(json({ data: [] }))
      if (url.includes('/closure-policy/reviewer-roles')) return Promise.resolve(json({ data: [], next_page_url: null, prev_page_url: null }))
      if (url.endsWith('/lifecycle')) return Promise.resolve(json(lifecycle))

      return Promise.resolve(json({ data: [] }))
    })

    vi.stubGlobal('fetch', fetchMock)
    render(<BusinessLifecycleSettings />)

    await userEvent.selectOptions(await screen.findByRole('combobox', { name: 'Business entity' }), 'biz-1')
    const policyPanel = await screen.findByText('Transition approval policy').then(node => node.closest('div.space-y-3') as HTMLElement)

    await userEvent.type(within(policyPanel).getByLabelText('Reason'), 'Tighten closure controls')
    await userEvent.click(within(policyPanel).getByLabelText('I confirm the security impact.'))
    await userEvent.click(within(policyPanel).getByRole('button', { name: 'Submit policy change' }))

    await waitFor(() => expect(screen.getByRole('status')).toHaveTextContent('Policy change submitted for independent approval.'))
    const [, request] = fetchMock.mock.calls.find(([url, init]) => String(url).includes('/closure-policy') && (init as RequestInit | undefined)?.method === 'POST') as [string, RequestInit]
    const body = JSON.parse(String(request.body))

    expect(body).toMatchObject({ target_state: 'Active', expected_version: 3, risk_confirmed: true, expiry_minutes: 60 })
    expect(body.stages).toEqual([{ reviewers: ['UA0001'], reviewer_roles: ['R1'], required: 2 }])
  })

  it('renders reviewer queue and prevents decisions for ineligible reviewers', async () => {
    vi.stubGlobal('fetch', vi.fn((url: string) => {
      if (url.includes('authorization/lifecycle-targets')) return Promise.resolve(json({ data: [entity], next_page_url: null, prev_page_url: null }))
      if (url.includes('/lifecycle/closure-approvals')) return Promise.resolve(json({ ...queue, data: [{ ...queue.data[0], can_decide: false }] }))
      if (url.endsWith('/lifecycle')) return Promise.resolve(json(lifecycle))

      return Promise.resolve(json({ data: [] }))
    }))
    render(<BusinessLifecycleSettings />)
    await userEvent.selectOptions(await screen.findByRole('combobox', { name: 'Business entity' }), 'biz-1')
    expect(await screen.findByText('Business status change · Suspended')).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Approve' })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Reject' })).not.toBeInTheDocument()
  })
})

  it('renders proposed transition stages on a pending lifecycle request and records a vote', async () => {
    const fetchMock = vi.fn((url: string, init?: RequestInit) => {
      if (init?.method === 'POST') return Promise.resolve(json({ status: 'pending' }))
      if (url.includes('authorization/lifecycle-targets')) return Promise.resolve(json({ data: [entity], next_page_url: null, prev_page_url: null }))
      if (url.includes('/lifecycle/closure-approvals')) return Promise.resolve(json({ data: [{ ...queue.data[0], request_kind: 'policy_change', proposed_policy: { expiry: 30 }, policy_version: 5, stage: 0, proposed_stages: [{ reviewers: ['UA0001'], reviewer_roles: ['R1'], required: 2 }] }] }))
      if (url.endsWith('/lifecycle')) return Promise.resolve(json(lifecycle))

      return Promise.resolve(json({ data: [] }))
    })

    vi.stubGlobal('fetch', fetchMock)
    render(<BusinessLifecycleSettings />)
    await userEvent.selectOptions(await screen.findByRole('combobox', { name: 'Business entity' }), 'biz-1')

    expect(await screen.findByText('Approval policy change · Suspended')).toBeInTheDocument()
    expect(screen.getByText(/Stage 1: 2 required; users: UA0001; roles: R1/)).toBeInTheDocument()
    expect(screen.getByText(/Policy version: 5; expiry: 30 minutes/)).toBeInTheDocument()

    await userEvent.click(await screen.findByRole('button', { name: 'Approve' }))
    await waitFor(() => expect(screen.getByRole('status')).toHaveTextContent('Vote recorded; further approval required.'))
    const [voteUrl] = fetchMock.mock.calls.find(([, init]) => (init as RequestInit | undefined)?.method === 'POST') as [string, RequestInit]

    expect(voteUrl).toContain('/lifecycle/closure-approvals/request-1')
  })

  it('surfaces a controlled error when a lifecycle submission fails', async () => {
    vi.stubGlobal('fetch', vi.fn((url: string, init?: RequestInit) => {
      if (init?.method === 'POST') return Promise.resolve({ ok: false, status: 422, json: vi.fn().mockResolvedValue({ message: 'Version conflict' }) })
      if (url.includes('authorization/lifecycle-targets')) return Promise.resolve(json({ data: [entity], next_page_url: null, prev_page_url: null }))
      if (url.includes('/lifecycle/closure-approvals')) return Promise.resolve(json({ data: [] }))
      if (url.endsWith('/lifecycle')) return Promise.resolve(json(lifecycle))

      return Promise.resolve(json({ data: [] }))
    }))
    render(<BusinessLifecycleSettings />)
    await userEvent.selectOptions(await screen.findByRole('combobox', { name: 'Business entity' }), 'biz-1')
    await userEvent.selectOptions(await screen.findByRole('combobox', { name: 'New status' }), 'Suspended')
    await userEvent.type(screen.getByLabelText('Reason'), 'Planned maintenance')
    await userEvent.click(screen.getByRole('button', { name: 'Submit status change' }))

    await waitFor(() => expect(screen.getByRole('alert')).toHaveTextContent('Version conflict'))
    expect(screen.getByRole('status')).toHaveTextContent('')
  })

  it('edits an approval policy stage before submitting, applying the stage update', async () => {
    const fetchMock = vi.fn((url: string, init?: RequestInit) => {
      if (init?.method === 'POST' && String(url).includes('/closure-policy')) return Promise.resolve(json({ status: 'pending' }))
      if (init?.method === 'POST') return Promise.resolve(json({ status: 'approved' }))
      if (url.includes('authorization/lifecycle-targets')) return Promise.resolve(json({ data: [closureEntity], next_page_url: null, prev_page_url: null }))
      if (url.includes('/lifecycle/closure-policy')) return Promise.resolve(json(closurePolicy))
      if (url.includes('/lifecycle/closure-approvals')) return Promise.resolve(json({ data: [] }))
      if (url.includes('/closure-policy/reviewer-roles')) return Promise.resolve(json({ data: [], next_page_url: null, prev_page_url: null }))
      if (url.endsWith('/lifecycle')) return Promise.resolve(json(lifecycle))

      return Promise.resolve(json({ data: [] }))
    })

    vi.stubGlobal('fetch', fetchMock)
    render(<BusinessLifecycleSettings />)
    await userEvent.selectOptions(await screen.findByRole('combobox', { name: 'Business entity' }), 'biz-1')
    const policyPanel = await screen.findByText('Transition approval policy').then(node => node.closest('div.space-y-3') as HTMLElement)

    await userEvent.type(within(policyPanel).getByLabelText('Reason'), 'Require an extra vote')
    await userEvent.clear(within(policyPanel).getByLabelText('Required independent votes'))
    await userEvent.type(within(policyPanel).getByLabelText('Required independent votes'), '3')
    await userEvent.click(within(policyPanel).getByLabelText('I confirm the security impact.'))
    await userEvent.click(within(policyPanel).getByRole('button', { name: 'Submit policy change' }))

    await waitFor(() => expect(screen.getByRole('status')).toHaveTextContent('Policy change submitted for independent approval.'))
    const [, request] = fetchMock.mock.calls.find(([url, init]) => String(url).includes('/closure-policy') && (init as RequestInit | undefined)?.method === 'POST') as [string, RequestInit]
    const body = JSON.parse(String(request.body))

    expect(body.stages).toEqual([{ reviewers: ['UA0001'], reviewer_roles: ['R1'], required: 3 }])
  })
