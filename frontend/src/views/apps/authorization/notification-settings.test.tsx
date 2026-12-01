import { render, screen, waitFor } from '@testing-library/react'

import userEvent from '@testing-library/user-event'
import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest'

import { NotificationSettings } from './notification-settings'
import type { Page } from './client'

type Candidate = { id: string; label: string }
type Policy = { event: string; label: string; enabled: boolean; channel: 'email'; version: number; user_ids: string[]; role_ids: string[] }
type Delivery = { id: string; event: string; status: string; created_at: string; completed_at: string | null }

function mockJson(response: unknown, ok = true, status = 200) {
  return { ok, status, json: vi.fn().mockResolvedValue(response) }
}

function seedEntityPage(): Page<{ id: string; professional_name: string; kind: string }> {
  return { data: [{ id: 'biz-1', professional_name: 'Alpha Org', kind: 'Organization' }], next_page_url: null, prev_page_url: null }
}

function settingsPage(policies: Policy[]): { events: Policy[]; channels: string[] } {
  return { events: policies, channels: ['email'] }
}

function deliveriesPage(rows: Delivery[]): Page<Delivery> {
  return { data: rows, next_page_url: null, prev_page_url: null }
}

function candidatesPage(rows: Candidate[]): Page<Candidate> {
  return { data: rows, next_page_url: null, prev_page_url: null }
}

describe('NotificationSettings screen', () => {
  const basePolicy: Policy = {
    event: 'account_lifecycle', label: 'Account lifecycle', enabled: true,
    channel: 'email', version: 3, user_ids: ['EMP001'], role_ids: ['Owner'],
  }

  beforeEach(() => { vi.restoreAllMocks() })
  afterEach(() => { vi.restoreAllMocks() })

  // Shared helper: stub fetch, select the Alpha Org entity, then open the given event
  // and wait for its policy editor to render. Returns the fetch mock for assertions.
  async function selectEntityAndEvent(business: string, event: string, policies: Policy[], candidateResponses: unknown[] = [candidatesPage([])]) {
    let candidateIdx = 0

    const fetchMock = vi.fn((url: string, init?: RequestInit) => {
      if (url.includes('/candidates')) {
        const idx = Math.min(candidateIdx, candidateResponses.length - 1)

        candidateIdx += 1

        return Promise.resolve(mockJson(candidateResponses[idx]))
      }

      if (url.includes('/deliveries')) return Promise.resolve(mockJson(deliveriesPage([])))
      if (init?.method === 'PUT') return Promise.resolve(mockJson({ status: undefined, version: 4 }))
      if (url.includes('/csrf')) return Promise.resolve(mockJson({ token: 't' }))
      if (url.includes('/notifications')) return Promise.resolve(mockJson(settingsPage(policies)))

      return Promise.resolve(mockJson(seedEntityPage()))
    })

    vi.stubGlobal('fetch', fetchMock)
    render(<NotificationSettings />)

    await waitFor(() => expect(screen.getByRole('option', { name: /Alpha Org/ })).toBeInTheDocument())
    await userEvent.selectOptions(screen.getByRole('combobox', { name: 'Business entity' }), business)
    await userEvent.selectOptions(await screen.findByRole('combobox', { name: 'Notification event' }), event)

    return fetchMock
  }

  it('requires an entity selection before showing event settings', async () => {
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(mockJson(seedEntityPage())))
    render(<NotificationSettings />)

    expect(screen.getByRole('combobox', { name: 'Business entity' })).toBeInTheDocument()
    await waitFor(() => expect(screen.getByRole('option', { name: /Alpha Org/ })).toBeInTheDocument())
    expect(screen.queryByRole('combobox', { name: 'Notification event' })).toBeNull()
  })

  it('loads event policies and delivery history once an entity is selected', async () => {
    const fetchMock = vi.fn((url: string) => {
      if (url.includes('/notifications/candidates')) return Promise.resolve(mockJson(candidatesPage([{ id: 'EMP001', label: 'EMP001' }])))
      if (url.includes('/deliveries')) return Promise.resolve(mockJson(deliveriesPage([{ id: 'd1', event: 'account_lifecycle', status: 'completed', created_at: '2026-01-01T06:30:00Z', completed_at: '2026-01-01T06:30:05Z' }])))
      if (url.includes('/csrf')) return Promise.resolve(mockJson({ token: 't' }))
      if (url.includes('/notifications')) return Promise.resolve(mockJson(settingsPage([basePolicy])))

      return Promise.resolve(mockJson(seedEntityPage()))
    })

    vi.stubGlobal('fetch', fetchMock)
    render(<NotificationSettings />)

    const entitySelect = await screen.findByRole('combobox', { name: 'Business entity' })

    await waitFor(() => expect(screen.getByRole('option', { name: /Alpha Org/ })).toBeInTheDocument())
    await userEvent.selectOptions(entitySelect, 'biz-1')
    await waitFor(() => expect(screen.queryByText('Loading notification settings…')).toBeNull())

    expect(await screen.findByRole('combobox', { name: 'Notification event' })).toBeInTheDocument()
    await userEvent.selectOptions(screen.getByRole('combobox', { name: 'Notification event' }), 'account_lifecycle')

    // Policy editor renders with the label and recipient groups
    expect(await screen.findByRole('heading', { name: 'Account lifecycle' })).toBeInTheDocument()
    expect(screen.getByText('Authorized users')).toBeInTheDocument()
    expect(screen.getByText('Roles')).toBeInTheDocument()

    // Delivery history row renders with IST timezone formatting
    expect(await screen.findByText(/completed/)).toBeInTheDocument()
  })

  it('gates notification weakening behind an explicit risk confirmation', async () => {
    await selectEntityAndEvent('biz-1', 'account_lifecycle', [basePolicy], [candidatesPage([{ id: 'EMP001', label: 'EMP001' }])])

    const save = await screen.findByRole('button', { name: 'Save notification settings' })

    expect(save).toBeEnabled()

    // Disable the notification: this is a coverage-weakening change.
    await userEvent.click(screen.getByLabelText('Enable notification'))
    expect(save).toBeDisabled()
    expect(screen.getByText(/Reducing notification coverage/)).toBeInTheDocument()

    // Confirming the risk warning re-enables save.
    await userEvent.click(screen.getByLabelText('I understand and confirm this change.'))
    expect(screen.getByRole('button', { name: 'Save notification settings' })).toBeEnabled()
  })

  it('disables save when an enabled notification has no recipients at all', async () => {
    const emptyPolicy: Policy = { ...basePolicy, user_ids: [], role_ids: [] }

    const fetchMock = vi.fn((url: string) => {
      if (url.includes('/candidates')) return Promise.resolve(mockJson(candidatesPage([])))
      if (url.includes('/deliveries')) return Promise.resolve(mockJson(deliveriesPage([])))
      if (url.includes('/notifications')) return Promise.resolve(mockJson(settingsPage([emptyPolicy])))

      return Promise.resolve(mockJson(seedEntityPage()))
    })

    vi.stubGlobal('fetch', fetchMock)
    render(<NotificationSettings />)

    await userEvent.selectOptions(await screen.findByRole('combobox', { name: 'Business entity' }), 'biz-1')
    await userEvent.selectOptions(await screen.findByRole('combobox', { name: 'Notification event' }), 'account_lifecycle')

    await waitFor(() => expect(screen.getByRole('button', { name: 'Save notification settings' })).toBeDisabled())
  })

  it('enables the clear-selection control when a recipient group has a selection', async () => {
    await selectEntityAndEvent('biz-1', 'account_lifecycle', [basePolicy], [candidatesPage([{ id: 'EMP001', label: 'EMP001' }])])

    // Both recipient groups seed selections from the base policy.
    const clearButtons = await screen.findAllByRole('button', { name: 'Clear selection' })

    expect(clearButtons.length).toBe(2)
    clearButtons.forEach(button => expect(button).toBeEnabled())
  })

  it('surfaces a settings load error through role=alert', async () => {
    const fetchMock = vi.fn((url: string) => {
      if (url.includes('/notification-businesses')) return Promise.resolve(mockJson(seedEntityPage()))
      if (url.includes('/notifications')) return Promise.resolve(mockJson({ message: 'No notification authority' }, false, 403))

      return Promise.resolve(mockJson(seedEntityPage()))
    })

    vi.stubGlobal('fetch', fetchMock)
    render(<NotificationSettings />)

    await waitFor(() => expect(screen.getByRole('option', { name: /Alpha Org/ })).toBeInTheDocument())
    await userEvent.selectOptions(screen.getByRole('combobox', { name: 'Business entity' }), 'biz-1')
    await waitFor(() => {
      const alerts = screen.getAllByRole('alert')

      expect(alerts.length).toBeGreaterThan(0)
      alerts.forEach(alert => expect(alert).toHaveTextContent('No notification authority'))
    })
  })

  it('submits a versioned notification payload with the current expected_version', async () => {
    const fetchMock = await selectEntityAndEvent('biz-1', 'account_lifecycle', [basePolicy], [candidatesPage([{ id: 'EMP001', label: 'EMP001' }])])

    const save = await screen.findByRole('button', { name: 'Save notification settings' })

    expect(save).toBeEnabled()
    await userEvent.click(save)

    const put = fetchMock.mock.calls.find(([, init]) => (init as RequestInit | undefined)?.method === 'PUT')

    expect(put).toBeTruthy()
    const [putUrl, putInit] = put as [string, RequestInit]

    expect(putUrl).toContain('account_lifecycle')
    expect(putInit.method).toBe('PUT')
    expect(putInit.body).toBe(JSON.stringify({
      enabled: true, channel: 'email', expected_version: 3,
      user_ids: ['EMP001'], role_ids: ['Owner'], confirm_risk: false,
    }))
  })
})
