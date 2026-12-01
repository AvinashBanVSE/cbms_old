'use client'

import { useEffect, useRef, useState } from 'react'

import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { reviewerIds } from './catalogue-contract'
import type { CatalogueReviewer, PolicyReviewerRole } from './catalogue-contract'

export type Page<T> = { data: T[]; next_page_url: string | null; prev_page_url: string | null }
export type Entity = { id: string; professional_name: string; kind: string; tenant_id?: string | null; can_execute?: boolean; can_configure_closure?: boolean; policy_states?: string[] }

export async function api<T>(path: string, method = 'GET', body?: unknown, signal?: AbortSignal): Promise<T> {
  const headers: Record<string, string> = { Accept: 'application/json' }

  if (method !== 'GET') {
    const csrf = await fetch('/api/v1/csrf', { credentials: 'include', cache: 'no-store', signal })

    if (!csrf.ok) throw new Error('Session initialization failed')
    headers['X-CSRF-TOKEN'] = (await csrf.json()).token
    headers['Content-Type'] = 'application/json'
  }

  const response = await fetch(`/api/v1/${path}`, { method, credentials: 'include', cache: 'no-store', headers, body: body === undefined ? undefined : JSON.stringify(body), signal })
  const data = await response.json().catch(() => ({}))

  if (!response.ok) throw new Error(data.message || `Request failed (${response.status})`)

  return data as T
}

// Distinguish a valid empty list from a malformed payload. Returns null when the response is not
// an array, so callers can render a controlled error state instead of a misleading empty-success.
// This is the canonical authorization-screen guard: never derive an empty-success from untrusted data.
export function toArray<T>(value: unknown): T[] | null {
  return Array.isArray(value) ? (value as T[]) : null
}

// Derive a list from an authoritative array endpoint while preserving the four response states the
// consumers must distinguish: loading, request/authorization failure (`error`), valid empty
// (`list.length === 0`), and a malformed success payload (`malformed`). A malformed payload must
// surface a controlled error, never a misleading empty-success.
export function useList<T>(page: { data?: unknown; error?: string; loading: boolean }) {
  const malformed = !page.loading && !page.error && page.data !== undefined && !Array.isArray(page.data)

  return { list: (toArray<T>(page.data) ?? []) as T[], malformed, error: page.error, loading: page.loading }
}

export function usePage<T>(path: string | null, revision = 0) {
  const [result, setResult] = useState<{ key: string; value?: T; error?: string }>({ key: '' })
  const request = useRef(0)
  const key = `${path}:${revision}`

  useEffect(() => {
    if (!path) return
    const requestId = ++request.current

    // Discovery reads may outlive a parent rerender; the request guard discards stale results.
    // Aborting here can cancel a valid response during AuthGate/session reconciliation and leave
    // the picker empty even though the backend completed the request successfully.
    api<T>(path).then(value => {
      if (request.current === requestId) setResult({ key, value })
    }).catch(error => {
      if (request.current === requestId) setResult({ key, error: String(error.message || error) })
    })
  }, [path, revision, key])

  return { data: result.key === key ? result.value : undefined, error: result.key === key ? result.error : undefined, loading: Boolean(path && result.key !== key) }
}

export function Pager({ page, setPage, data }: { page: number; setPage: (page: number) => void; data?: Page<unknown> }) {
  return <div className='flex items-center gap-2'><Button type='button' variant='outline' disabled={page === 1} onClick={() => setPage(page - 1)}>Previous</Button><span>Page {page}</span><Button type='button' variant='outline' disabled={!data?.next_page_url} onClick={() => setPage(page + 1)}>Next</Button></div>
}

export function EntityPicker({ value, onChange, disabled = false, discoveryPath = 'authorization/entities' }: { value: Entity | null; onChange: (entity: Entity | null) => void; disabled?: boolean; discoveryPath?: string }) {
  const [search, setSearch] = useState('')
  const [page, setPage] = useState(1)
  const { data, error, loading } = usePage<Page<Entity>>(`${discoveryPath}${discoveryPath.includes('?') ? '&' : '?'}search=${encodeURIComponent(search)}&page=${page}`)

  return <div className='space-y-2'><label className='block text-sm font-medium'>Business entity</label><Input disabled={disabled} placeholder='Search business name' value={search} onChange={e => {
    const next = e.target.value

    setSearch(next)
    setPage(1)
  }} />
    {value && <p className='text-sm'>Selected: {value.professional_name} ({value.kind})</p>}
    {error && <p role='alert'>{error}</p>}{loading && <p>Loading entities…</p>}
    <select className='w-full rounded-md border bg-background p-2' aria-label='Business entity' disabled={disabled || loading} value={data?.data.some(e => e.id === value?.id) ? value?.id : ''} onChange={e => onChange(data?.data.find(item => item.id === e.target.value) ?? null)}><option key='empty-business' value=''>Choose business</option>{data?.data.map(e => <option key={e.id} value={e.id}>{e.professional_name} · {e.kind}</option>)}</select>
    <Pager page={page} setPage={setPage} data={data} /></div>
}

export { splitCodes } from './client-contract'

export function ReviewerCandidatePicker({ searchPath, value, onChange, disabled, roles = false }: { searchPath: (search: string, page: number) => string; value: string; onChange: (value: string) => void; disabled: boolean; roles?: boolean }) {
  const [open, setOpen] = useState(false)
  const [search, setSearch] = useState('')
  const [page, setPage] = useState(1)
  const candidates = usePage<Page<CatalogueReviewer | PolicyReviewerRole>>(open ? searchPath(search, page) : null)
  const selected = reviewerIds(value)

  return <div className='space-y-2'>
    <Button type='button' variant='outline' disabled={disabled} onClick={() => setOpen(old => !old)}>{open ? 'Close reviewer search' : roles ? 'Find reviewer roles' : 'Find independent reviewer candidates'}</Button>
    {open && <>
      <label className='block text-sm'>Search by {roles ? 'role name' : 'user code'}<Input disabled={disabled} value={search} maxLength={roles ? 100 : 6} onChange={event => { setSearch(roles ? event.target.value : event.target.value.toUpperCase().replace(/[^A-Z0-9]/g, '')); setPage(1) }} /></label>
      {candidates.loading && <p>Loading reviewers…</p>}{candidates.error && <p role='alert'>{candidates.error}</p>}
      {candidates.data?.data.length === 0 && <p>No eligible candidates on this page.</p>}
      <div className='grid gap-1'>{candidates.data?.data.map(candidate => <label className='flex gap-2 text-sm' key={candidate.id}>
        <input type='checkbox' disabled={disabled || (!selected.includes(candidate.id) && selected.length >= 10)} checked={selected.includes(candidate.id)} onChange={event => onChange((event.target.checked ? [...selected, candidate.id] : selected.filter(id => id !== candidate.id)).join(', '))} />{'code' in candidate ? candidate.code : `${candidate.label} · ${candidate.business_id}`}
      </label>)}</div>
      <div className='flex items-center gap-2'><Button type='button' variant='outline' disabled={disabled || page === 1} onClick={() => setPage(old => old - 1)}>Previous</Button><span>Page {page}</span><Button type='button' variant='outline' disabled={disabled || !candidates.data?.next_page_url} onClick={() => setPage(old => old + 1)}>Next</Button></div>
      <p className='text-sm text-muted-foreground'>Candidates are suggestions only. Configured stages take precedence and authority is checked again at submission and approval.</p>
    </>}
  </div>
}
