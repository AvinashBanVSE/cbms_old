'use client'

import { useEffect, useState } from 'react'

import { Button } from '@/components/ui/button'
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card'
import { Input } from '@/components/ui/input'

type PortalUser = { id: string; code: string; email: string; state: string; session_version: number }
type DirectoryResponse = { data?: PortalUser[]; portal_id?: string; permissions?: Record<string, string>; user_code?: string; delivery?: string; state?: string; message?: string }

export default function MainPortalUserDirectory() {
  const [users, setUsers] = useState<PortalUser[]>([])
  const [permissionLabels, setPermissionLabels] = useState<Record<string, string>>({})
  const [portalId, setPortalId] = useState('')
  const [loading, setLoading] = useState(true)
  const [email, setEmail] = useState('')
  const [permissions, setPermissions] = useState<string[]>([])
  const [reason, setReason] = useState('')
  const [message, setMessage] = useState('')
  const [error, setError] = useState('')
  const [busyCode, setBusyCode] = useState('')
  const [reissueReason, setReissueReason] = useState<Record<string, string>>({})
  const [lifecycleReason, setLifecycleReason] = useState<Record<string, string>>({})

  async function request(path: string, init?: RequestInit) {
    const csrf = await fetch('/api/v1/csrf').then(response => response.json()) as { token: string }
    const response = await fetch(`/api/v1/${path}`, { ...init, headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf.token, ...(init?.headers ?? {}) } })
    const body = await response.json().catch(() => null) as DirectoryResponse

    if (!response.ok) throw new Error(body?.message ?? `Request failed (${response.status})`)

    return body
  }

  async function load() {
    try {
      const body = await request('portal-users')

      setUsers(body.data ?? [])
      setPortalId(body.portal_id ?? '')
      setPermissionLabels(body.permissions ?? {})
      setError('')
    } catch (cause) { setError(cause instanceof Error ? cause.message : 'Unable to load Main Portal users.') } finally { setLoading(false) }
  }

  useEffect(() => {
    const timer = window.setTimeout(() => {
      void load()
    }, 0)

    return () => window.clearTimeout(timer)

    // The loader is intentionally stable for the initial directory request.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [])

  async function create(event: React.FormEvent) {
    event.preventDefault(); setMessage(''); setError('')

    try {
      const body = await request('portal-users', { method: 'POST', body: JSON.stringify({ email, permissions, reason }) })

      setMessage(`Account created. User code: ${body.user_code}. Delivery: ${body.delivery}.`)
      setEmail(''); setReason(''); await load()
    } catch (cause) { setError(cause instanceof Error ? cause.message : 'Account creation failed.') }
  }

  async function reissue(user: PortalUser) {
    setBusyCode(user.code); setMessage(''); setError('')

    try { const body = await request(`portal-users/${user.code}/resend`, { method: 'POST', body: JSON.stringify({ reason: reissueReason[user.code] ?? '' }) });

 setMessage(`Credential reissue for ${user.code}: ${body.delivery}.`); await load() }
    catch (cause) { setError(cause instanceof Error ? cause.message : 'Credential reissue failed.') }
    finally { setBusyCode('') }
  }

  async function lifecycle(user: PortalUser, state: 'Suspend' | 'Deactivated' | 'Terminated') {
    setBusyCode(user.code); setMessage(''); setError('')

    try { const body = await request(`portal/${portalId}/users/${user.code}/lifecycle`, { method: 'POST', body: JSON.stringify({ state, expected_state: user.state, reason: lifecycleReason[user.code] ?? '' }) });

 setMessage(`${user.code}: ${body.state}.`); await load() }
    catch (cause) { setError(cause instanceof Error ? cause.message : 'Lifecycle update failed.') }
    finally { setBusyCode('') }
  }

  return <div className='flex flex-col gap-6'>
    <div><h1 className='text-2xl font-semibold'>Main Portal User Directory</h1><p className='text-sm text-muted-foreground'>Independent Main Portal accounts. Sub-Portal and Organization accounts are managed in their own contexts.</p></div>
    {loading && <p role='status'>Loading Main Portal users…</p>}
    <Card><CardHeader><CardTitle>Create Main Portal user</CardTitle></CardHeader><CardContent><form className='space-y-3' onSubmit={create}><label className='block text-sm'>Email<Input required type='email' value={email} onChange={event => setEmail(event.target.value)} /></label><fieldset><legend className='text-sm'>Initial permissions</legend>{Object.entries(permissionLabels).map(([permission, label]) => <label className='mr-4 inline-flex gap-2 text-sm' key={permission}><input type='checkbox' checked={permissions.includes(permission)} onChange={event => setPermissions(current => event.target.checked ? [...current, permission] : current.filter(item => item !== permission))} />{label}</label>)}</fieldset><label className='block text-sm'>Reason<Input required maxLength={500} value={reason} onChange={event => setReason(event.target.value)} /></label><Button type='submit' disabled={permissions.length === 0}>Create account</Button></form></CardContent></Card>
    {message && <p role='status'>{message}</p>}{error && <p role='alert'>{error}</p>}
    <Card><CardHeader><CardTitle>{users.length} Main Portal users</CardTitle></CardHeader><CardContent>{users.length === 0 ? <p className='text-sm text-muted-foreground'>No independent Main Portal users exist yet.</p> : <div className='space-y-3'>{users.map(user => <div className='rounded border p-3' key={user.id}><div className='flex items-center justify-between'><span><strong>{user.code}</strong> · {user.email}</span><span className='text-sm text-muted-foreground'>{user.state}</span></div>{user.state === 'Pending Verification' && <div className='mt-3 flex flex-wrap items-end gap-2'><label className='text-sm'>Reissue reason<Input value={reissueReason[user.code] ?? ''} onChange={event => setReissueReason(current => ({ ...current, [user.code]: event.target.value }))} /></label><Button type='button' disabled={busyCode === user.code || !(reissueReason[user.code] ?? '').trim()} onClick={() => void reissue(user)}>Reissue credentials</Button></div>}{user.state === 'Active' && <div className='mt-3 flex flex-wrap items-end gap-2'><label className='text-sm'>Lifecycle reason<Input value={lifecycleReason[user.code] ?? ''} onChange={event => setLifecycleReason(current => ({ ...current, [user.code]: event.target.value }))} /></label><Button type='button' disabled={busyCode === user.code || !(lifecycleReason[user.code] ?? '').trim()} onClick={() => void lifecycle(user, 'Suspend')}>Suspend</Button><Button type='button' disabled={busyCode === user.code || !(lifecycleReason[user.code] ?? '').trim()} onClick={() => void lifecycle(user, 'Deactivated')}>Deactivate</Button><Button type='button' disabled={busyCode === user.code || !(lifecycleReason[user.code] ?? '').trim()} onClick={() => void lifecycle(user, 'Terminated')}>Terminate</Button></div>}{['Suspended', 'Deactivated'].includes(user.state) && <div className='mt-3 flex flex-wrap items-end gap-2'><label className='text-sm'>Restoration reason<Input value={lifecycleReason[user.code] ?? ''} onChange={event => setLifecycleReason(current => ({ ...current, [user.code]: event.target.value }))} /></label><span className='text-sm text-muted-foreground'>Restoration uses the configured approval workflow.</span></div>}</div>)}</div>}</CardContent></Card>
  </div>
}
