'use client'

import { useEffect, useState } from 'react'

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

// A malformed (non-array) payload must surface a controlled error, never a misleading empty-success.
export function toArray<T>(value: unknown): T[] | null {
  return Array.isArray(value) ? (value as T[]) : null
}

export function usePagedList<T>(path: string, revision = 0) {
  const [state, setState] = useState<{ key: string; rows: T[] | null; error?: string; next: string | null }>({ key: '', rows: null, next: null })
  const key = `${path}:${revision}`

  useEffect(() => {
    const controller = new AbortController()

    api<{ data?: unknown; next_page_url?: string | null }>(path, 'GET', undefined, controller.signal).then(payload => {
      if (controller.signal.aborted) return

      if (!Array.isArray(payload.data)) {
        setState({ key, rows: null, error: 'Malformed response received. Refresh before retrying.', next: null })

        return
      }

      setState({ key, rows: payload.data as T[], next: payload.next_page_url ?? null })
    }).catch(error => {
      if (!controller.signal.aborted) setState({ key, rows: null, error: String(error.message || error), next: null })
    })

    return () => controller.abort()
  }, [key, path])

  return { rows: state.key === key ? state.rows : null, error: state.key === key ? state.error : undefined, next: state.key === key ? state.next : null, loading: state.key !== key }
}

export function useObject<T>(path: string, revision = 0) {
  const [state, setState] = useState<{ key: string; value?: T; error?: string }>({ key: '' })
  const key = `${path}:${revision}`

  useEffect(() => {
    const controller = new AbortController()

    api<T>(path, 'GET', undefined, controller.signal).then(value => {
      if (!controller.signal.aborted) setState({ key, value })
    }).catch(error => {
      if (!controller.signal.aborted) setState({ key, error: String(error.message || error) })
    })

    return () => controller.abort()
  }, [key, path])

  return { value: state.key === key ? state.value : undefined, error: state.key === key ? state.error : undefined, loading: state.key !== key }
}

export function State({ loading, error, empty, children }: { loading: boolean; error?: string; empty: boolean; children: React.ReactNode }) {
  if (loading) return <p className='text-sm text-muted-foreground'>Loading…</p>
  if (error) return <p role='alert' className='text-sm text-destructive'>{error}</p>
  if (empty) return <p className='text-sm text-muted-foreground'>No records found.</p>

  return <>{children}</>
}
