import { useState } from 'react'

import { render, screen, waitFor, act } from '@testing-library/react'

import userEvent from '@testing-library/user-event'
import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest'

import { api, usePage, Pager, EntityPicker, ReviewerCandidatePicker } from './client'
import type { Page, Entity } from './client'

function mockFetchOnce(response: unknown, ok = true, init: ResponseInit = {}) {
  const json = vi.fn().mockResolvedValue(response)

  return { ok, json, status: init.status ?? 200, ...init } as unknown as Response
}

describe('authorization api client', () => {
  beforeEach(() => { vi.restoreAllMocks() })
  afterEach(() => { vi.restoreAllMocks() })

  it('performs a GET with credentials and returns parsed data', async () => {
    const fetchMock = vi.fn().mockResolvedValue(mockFetchOnce({ id: 'abc', professional_name: 'Alpha' }))

    vi.stubGlobal('fetch', fetchMock)

    const result = await api<{ id: string }>('authorization/entities')

    expect(result.id).toBe('abc')
    const [url, options] = fetchMock.mock.calls[0]

    expect(url).toBe('/api/v1/authorization/entities')
    expect(options.method).toBe('GET')
    expect(options.credentials).toBe('include')

    // GET must not require a CSRF bootstrap
    expect(options.headers['X-CSRF-TOKEN']).toBeUndefined()
  })

  it('bootstraps CSRF and attaches the token for mutating methods', async () => {
    const fetchMock = vi.fn()
      .mockResolvedValueOnce(mockFetchOnce({ token: 'csrf-token-1' }))
      .mockResolvedValueOnce(mockFetchOnce({ status: 'pending' }))

    vi.stubGlobal('fetch', fetchMock)

    const result = await api<{ status?: string }>('authorization/roles', 'POST', { kind: 'governed' })

    expect(result.status).toBe('pending')
    const csrfCall = fetchMock.mock.calls[0]

    expect(csrfCall[0]).toBe('/api/v1/csrf')
    const writeCall = fetchMock.mock.calls[1]

    expect(writeCall[0]).toBe('/api/v1/authorization/roles')
    expect(writeCall[1].method).toBe('POST')
    expect(writeCall[1].headers['X-CSRF-TOKEN']).toBe('csrf-token-1')
    expect(writeCall[1].body).toBe(JSON.stringify({ kind: 'governed' }))
  })

  it('throws a session error when CSRF bootstrap fails', async () => {
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue({ ok: false, json: vi.fn().mockResolvedValue({}) }))

    await expect(api('authorization/roles', 'PUT', {})).rejects.toThrow('Session initialization failed')
  })

  it('surfaces the server message on an unsuccessful request', async () => {
    const fetchMock = vi.fn()
      .mockResolvedValueOnce(mockFetchOnce({ token: 'csrf-token-1' }))
      .mockResolvedValueOnce(mockFetchOnce({ message: 'Requester cannot self-approve' }, false, { status: 422 }))

    vi.stubGlobal('fetch', fetchMock)

    await expect(api('authorization/roles', 'POST', {})).rejects.toThrow('Requester cannot self-approve')
  })

  it('falls back to a status-code message when the body has none', async () => {
    const fetchMock = vi.fn()
      .mockResolvedValueOnce(mockFetchOnce({ token: 'csrf-token-1' }))
      .mockResolvedValueOnce(mockFetchOnce({}, false, { status: 403 }))

    vi.stubGlobal('fetch', fetchMock)

    await expect(api('authorization/roles', 'POST', {})).rejects.toThrow('Request failed (403)')
  })
})

describe('usePage hook', () => {
  it('does not issue a request when the path is null', async () => {
    const fetchMock = vi.fn()

    vi.stubGlobal('fetch', fetchMock)

    renderHook(() => usePage(null))

    expect(fetchMock).not.toHaveBeenCalled()
  })

  it('clears loading once the paged request resolves', async () => {
    let resolve: (value: { ok: boolean; status: number; json: () => Promise<unknown> }) => void = () => {}

    vi.stubGlobal('fetch', vi.fn().mockReturnValue(new Promise(r => { resolve = r })))
    const { result } = renderHook(() => usePage<Page<{ id: string }>>('authorization/entities'))

    expect(result.current.loading).toBe(true)
    act(() => resolve({ ok: true, status: 200, json: () => Promise.resolve({ data: [{ id: 'e1' }] }) }))
    await waitFor(() => expect(result.current.data?.data[0].id).toBe('e1'))
    expect(result.current.loading).toBe(false)
  })
})

describe('Pager component', () => {
  it('disables Previous on the first page', () => {
    render(<Pager page={1} setPage={() => {}} data={{ data: [], next_page_url: null, prev_page_url: null }} />)
    expect(screen.getByRole('button', { name: 'Previous' })).toBeDisabled()
    expect(screen.getByText('Page 1')).toBeInTheDocument()
  })

  it('disables Next when there is no next page', () => {
    render(<Pager page={2} setPage={() => {}} data={{ data: [], next_page_url: null, prev_page_url: '/p1' }} />)
    expect(screen.getByRole('button', { name: 'Next' })).toBeDisabled()
    expect(screen.getByRole('button', { name: 'Previous' })).toBeEnabled()
  })

  it('advances and goes back via setPage', async () => {
    const setPage = vi.fn()

    render(<Pager page={2} setPage={setPage} data={{ data: [], next_page_url: '/p3', prev_page_url: '/p1' }} />)
    await userEvent.click(screen.getByRole('button', { name: 'Next' }))
    expect(setPage).toHaveBeenCalledWith(3)
    await userEvent.click(screen.getByRole('button', { name: 'Previous' }))
    expect(setPage).toHaveBeenCalledWith(1)
  })
})

describe('EntityPicker component', () => {
  const page: Page<Entity> = {
    data: [
      { id: 'b1', professional_name: 'Alpha Org', kind: 'Organization' },
      { id: 'b2', professional_name: 'Beta Shop', kind: 'Shop' },
    ],
    next_page_url: null,
    prev_page_url: null,
  }

  beforeEach(() => { vi.restoreAllMocks() })
  afterEach(() => { vi.restoreAllMocks() })

  it('renders the discovered entities and selects one', async () => {
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(mockFetchOnce(page)))
    const onChange = vi.fn()

    render(<EntityPicker value={null} onChange={onChange} />)

    const select = await screen.findByRole('combobox', { name: 'Business entity' })

    await waitFor(() => expect(screen.getByText('Choose business')).toBeInTheDocument())
    expect(await screen.findByRole('option', { name: /Alpha Org/ })).toBeInTheDocument()
    expect(await screen.findByRole('option', { name: /Beta Shop/ })).toBeInTheDocument()

    await userEvent.selectOptions(select, 'b2')
    expect(onChange).toHaveBeenCalledWith(expect.objectContaining({ id: 'b2', kind: 'Shop' }))
  })

  it('shows the currently selected entity name', async () => {
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(mockFetchOnce(page)))
    const onChange = vi.fn()

    render(<EntityPicker value={page.data[0]} onChange={onChange} />)

    await waitFor(() => expect(screen.getByText(/Selected: Alpha Org/)).toBeInTheDocument())
    expect(await screen.findByRole('combobox', { name: 'Business entity' })).toHaveValue('b1')
  })

  it('disables the select while loading or when disabled', async () => {
    let resolve: (value: unknown) => void = () => {}

    vi.stubGlobal('fetch', vi.fn().mockReturnValue(new Promise(r => { resolve = r })))
    render(<EntityPicker value={null} onChange={() => {}} />)

    const select = screen.getByRole('combobox', { name: 'Business entity' })

    expect(select).toBeDisabled()
    expect(screen.getByText('Loading entities…')).toBeInTheDocument()

    act(() => resolve(mockFetchOnce(page)))
    await waitFor(() => expect(screen.getByRole('combobox', { name: 'Business entity' })).toBeEnabled())
  })

  it('disables the select when the disabled prop is set', async () => {
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(mockFetchOnce(page)))
    render(<EntityPicker value={null} onChange={() => {}} disabled />)

    await waitFor(() => expect(screen.getByRole('combobox', { name: 'Business entity' })).toBeDisabled())
  })

  it('reports a discovery error through role=alert', async () => {
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(mockFetchOnce({ message: 'No eligible entities' }, false, { status: 403 })))
    render(<EntityPicker value={null} onChange={() => {}} />)

    await waitFor(() => expect(screen.getByRole('alert')).toHaveTextContent('No eligible entities'))
  })
})

describe('ReviewerCandidatePicker component', () => {
  const candidates: Page<{ id: string; code?: string; label?: string; business_id?: string }> = {
    data: [{ id: 'u1', code: 'EMP001' }, { id: 'r1', label: 'Reviewer role', business_id: 'b1' }],
    next_page_url: null,
    prev_page_url: null,
  }

  beforeEach(() => { vi.restoreAllMocks() })
  afterEach(() => { vi.restoreAllMocks() })

  it('opens the reviewer search and toggles candidates', async () => {
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(mockFetchOnce(candidates)))
    const onChange = vi.fn()

    render(<ReviewerCandidatePicker searchPath={(s, p) => `authorization/reviewers?search=${s}&page=${p}`} value="" onChange={onChange} disabled={false} />)

    await userEvent.click(screen.getByRole('button', { name: 'Find independent reviewer candidates' }))
    expect(await screen.findByText(/Search by user code/)).toBeInTheDocument()
    expect(await screen.findByText('EMP001')).toBeInTheDocument()
    expect(await screen.findByText(/Reviewer role/)).toBeInTheDocument()

    const boxes = screen.getAllByRole('checkbox')

    await userEvent.click(boxes[0])
    expect(onChange).toHaveBeenCalledWith('u1')
  })

  it('limits selection to a maximum of ten candidates', async () => {
    const many: Page<{ id: string; code: string }> = { data: Array.from({ length: 12 }, (_, i) => ({ id: `u${i}`, code: `EMP${i}` })), next_page_url: null, prev_page_url: null }

    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(mockFetchOnce(many)))

    // Stateful wrapper so the controlled picker observes its own selection ceiling
    function Stateful() {
      const [value, setValue] = useState('')

      return <ReviewerCandidatePicker searchPath={(s, p) => `authorization/reviewers?search=${s}&page=${p}`} value={value} onChange={setValue} disabled={false} />
    }

    render(<Stateful />)

    await userEvent.click(screen.getByRole('button', { name: 'Find independent reviewer candidates' }))
    const boxes = await screen.findAllByRole('checkbox')


    // Select the first ten; unselected candidates beyond the ceiling must be disabled
    for (let i = 0; i < 10; i++) { await userEvent.click(boxes[i]) }
    const boxesAfter = screen.getAllByRole('checkbox')

    expect(boxesAfter[9]).toBeEnabled()
    expect(boxesAfter[10]).toBeDisabled()
    expect(boxesAfter[11]).toBeDisabled()
  })

  it('shows no eligible candidates copy on an empty page', async () => {
    const empty: Page<unknown> = { data: [], next_page_url: null, prev_page_url: null }

    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(mockFetchOnce(empty)))
    render(<ReviewerCandidatePicker searchPath={(s, p) => `authorization/reviewers?search=${s}&page=${p}`} value="" onChange={() => {}} disabled={false} />)

    await userEvent.click(screen.getByRole('button', { name: 'Find independent reviewer candidates' }))
    expect(await screen.findByText('No eligible candidates on this page.')).toBeInTheDocument()
  })

  it('searches by role name when roles is true', async () => {
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(mockFetchOnce(candidates)))
    render(<ReviewerCandidatePicker searchPath={(s, p) => `authorization/reviewer-roles?search=${s}&page=${p}`} value="" onChange={() => {}} disabled={false} roles />)

    await userEvent.click(screen.getByRole('button', { name: 'Find reviewer roles' }))
    expect(await screen.findByText(/Search by role name/)).toBeInTheDocument()
  })

  it('reports candidate discovery errors', async () => {
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(mockFetchOnce({ message: 'No reviewer authority' }, false, { status: 403 })))
    render(<ReviewerCandidatePicker searchPath={(s, p) => `authorization/reviewers?search=${s}&page=${p}`} value="" onChange={() => {}} disabled={false} />)

    await userEvent.click(screen.getByRole('button', { name: 'Find independent reviewer candidates' }))
    await waitFor(() => expect(screen.getByRole('alert')).toHaveTextContent('No reviewer authority'))
  })
})

// ---- helpers ----
function renderHook<T>(renderCallback: () => T) {
  const results: { current: T } = { current: undefined as unknown as T }

  function Probe() { results.current = renderCallback();

 return null }

  render(<Probe />)

  return { result: results }
}
