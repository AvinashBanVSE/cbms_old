import { act } from 'react'

import { render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest'

import { ModuleAvailabilitySettings } from './module-availability'

type TypeAvailability = { code: string; name: string; entity_kind: string; available: boolean; version: number }
type ModuleOverride = { code: string; name: string; type_available: boolean; decision: 'inherit' | 'grant' | 'restrict'; version: number; effective: boolean }

function mockJson(response: unknown, ok = true, status = 200) {
  return { ok, status, json: vi.fn().mockResolvedValue(response) }
}

function seedEntityPage() {
  return { data: [{ id: 'biz-1', professional_name: 'Alpha Org', kind: 'Organization' }], next_page_url: null, prev_page_url: null }
}

function typeRow(overrides: Partial<TypeAvailability> = {}): TypeAvailability {
  return { code: 'core', name: 'Core module', entity_kind: 'Organization', available: true, version: 2, ...overrides }
}

function overrideRow(overrides: Partial<ModuleOverride> = {}): ModuleOverride {
  return { code: 'core', name: 'Core module', type_available: true, decision: 'inherit', version: 5, effective: true, ...overrides }
}

function hostFetch({ types = [typeRow()], overrides = [overrideRow()], candidates }: { types?: TypeAvailability[]; overrides?: ModuleOverride[]; candidates?: unknown[] } = {}) {
  let candidateIdx = 0

  return vi.fn((url: string, init?: RequestInit) => {
    if (init?.method === 'PUT') return Promise.resolve(mockJson({ status: undefined, version: 9 }))
    if (url.includes('/module-businesses')) return Promise.resolve(mockJson(seedEntityPage()))

    if (url.includes('/candidates')) {
      const rows = candidates && candidateIdx < candidates.length ? candidates[candidateIdx] : { data: [] }

      candidateIdx += 1

      return Promise.resolve(mockJson(rows))
    }

    if (url.includes('/businesses/biz-1/modules')) return Promise.resolve(mockJson({ data: overrides }))
    if (url.includes('/commercial/modules')) return Promise.resolve(mockJson({ data: types }))

    return Promise.resolve(mockJson(seedEntityPage()))
  })
}

describe('ModuleAvailabilitySettings screen', () => {
  beforeEach(() => { vi.restoreAllMocks() })
  afterEach(() => { vi.restoreAllMocks() })

  it('renders nothing until the commercial catalogue authority resolves', async () => {
    let resolve: (value: unknown) => void = () => {}
    let calls = 0

    vi.stubGlobal('fetch', vi.fn(() => {
      calls += 1
      if (calls === 1) return new Promise(r => { resolve = r })

      return Promise.resolve(mockJson(seedEntityPage()))
    }))
    const { container } = render(<ModuleAvailabilitySettings />)

    expect(container).toBeEmptyDOMElement()
    await act(async () => { resolve(mockJson({ data: [typeRow()] })) })
  })

  it('renders the type catalogue and explains commercial availability grants no permissions', async () => {
    vi.stubGlobal('fetch', hostFetch())
    render(<ModuleAvailabilitySettings />)

    expect(await screen.findByRole('heading', { name: /Core module · Organization/ })).toBeInTheDocument()
    expect(screen.getByText(/Commercial availability does not assign user permissions/)).toBeInTheDocument()
  })

  it('shows the empty-catalogue notice when no modules are registered', async () => {
    vi.stubGlobal('fetch', hostFetch({ types: [] }))
    render(<ModuleAvailabilitySettings />)

    expect(await screen.findByText('No developed business modules are registered.')).toBeInTheDocument()
  })

  it('disables type save until the availability changes and a reason is supplied', async () => {
    vi.stubGlobal('fetch', hostFetch())
    render(<ModuleAvailabilitySettings />)

    const save = await screen.findByRole('button', { name: 'Save availability' })

    expect(save).toBeDisabled()

    const reasonInput = screen.getByLabelText('Reason')

    await userEvent.type(reasonInput, 'Enable for Organizations')
    expect(save).toBeDisabled() // no availability change yet

    await userEvent.click(screen.getByLabelText('Make available for this supported entity type'))
    expect(screen.getByRole('button', { name: 'Save availability' })).toBeEnabled()
  })

  it('submits a versioned availability payload with the reason', async () => {
    const fetchMock = hostFetch()

    vi.stubGlobal('fetch', fetchMock)
    render(<ModuleAvailabilitySettings />)

    await screen.findByRole('heading', { name: /Core module · Organization/ })
    await userEvent.type(screen.getByLabelText('Reason'), 'Enable for Organizations')
    await userEvent.click(screen.getByLabelText('Make available for this supported entity type'))
    await userEvent.click(screen.getByRole('button', { name: 'Save availability' }))

    await waitFor(() => expect(fetchMock.mock.calls.some(([, init]) => (init as RequestInit | undefined)?.method === 'PUT')).toBe(true))
    const [, putInit] = fetchMock.mock.calls.find(([, init]) => (init as RequestInit | undefined)?.method === 'PUT') as [string, RequestInit]

    expect(putInit.body).toBe(JSON.stringify({ available: false, expected_version: 2, reason: 'Enable for Organizations' }))
  })

  it('requires a reason and a decision change before allowing a business override save', async () => {
    vi.stubGlobal('fetch', hostFetch({ candidates: [seedEntityPage()] }))
    render(<ModuleAvailabilitySettings />)

    const entitySelect = await screen.findByRole('combobox', { name: 'Business entity' })

    await waitFor(() => expect(screen.getByRole('option', { name: /Alpha Org/ })).toBeInTheDocument())
    await userEvent.selectOptions(entitySelect, 'biz-1')

    const save = screen.getByRole('button', { name: 'Save override' })

    // No decision change yet -> save disabled regardless of reason.
    const reasonInputs = screen.getAllByLabelText('Reason')

    await userEvent.type(reasonInputs[reasonInputs.length - 1], 'Grant as complimentary')
    expect(save).toBeDisabled()

    // Choose the complimentary grant override -> now save enables.
    await userEvent.selectOptions(screen.getByRole('combobox', { name: 'Commercial override' }), 'grant')
    expect(screen.getByRole('button', { name: 'Save override' })).toBeEnabled()
  })

  it('restricts the complimentary-grant override when the entity type is not available', async () => {
    vi.stubGlobal('fetch', hostFetch({ overrides: [overrideRow({ type_available: false })], candidates: [seedEntityPage()] }))
    render(<ModuleAvailabilitySettings />)

    const entitySelect = await screen.findByRole('combobox', { name: 'Business entity' })

    await waitFor(() => expect(screen.getByRole('option', { name: /Alpha Org/ })).toBeInTheDocument())
    await userEvent.selectOptions(entitySelect, 'biz-1')

    await screen.findByRole('heading', { name: 'Core module' })
    expect(screen.getByText(/Disabled for this entity type/)).toBeInTheDocument()

    // The grant option is disabled for unsupported types.
    const grantOption = screen.getByRole('option', { name: 'Complimentary grant' })

    expect(grantOption).toBeDisabled()
  })

  it('surfaces an override load error through role=alert', async () => {
    const fetchMock = hostFetch({ candidates: [seedEntityPage()] })
    const original = fetchMock.getMockImplementation()!

    fetchMock.mockImplementation((url: string, init?: RequestInit) => {
      if (url.includes('/businesses/biz-1/modules')) return Promise.resolve(mockJson({ message: 'No commercial authority' }, false, 403))

      return original(url, init)
    })
    vi.stubGlobal('fetch', fetchMock)
    render(<ModuleAvailabilitySettings />)

    const entitySelect = await screen.findByRole('combobox', { name: 'Business entity' })

    await waitFor(() => expect(screen.getByRole('option', { name: /Alpha Org/ })).toBeInTheDocument())
    await userEvent.selectOptions(entitySelect, 'biz-1')

    await waitFor(() => expect(screen.getAllByRole('alert').some(a => a.textContent === 'No commercial authority')).toBe(true))
  })
})
