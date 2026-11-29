'use client'

import { useState } from 'react'

import { configurationSubmissionResult } from './catalogue-contract'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card'
import { Input } from '@/components/ui/input'
import { api, EntityPicker, Pager, usePage } from './client'
import type { Entity, Page } from './client'

type Policy = { event: string; label: string; enabled: boolean; channel: 'email'; version: number; user_ids: string[]; role_ids: string[] }
type Candidate = { id: string; label: string }
type Delivery = { id: string; event: string; status: string; created_at: string; completed_at: string | null }

function RecipientSelection({ path, type, selected, setSelected, busy }: { path: string; type: 'user' | 'role'; selected: string[]; setSelected: (ids: string[]) => void; busy: boolean }) {
  const [search, setSearch] = useState('')
  const [page, setPage] = useState(1)
  const candidates = usePage<Page<Candidate>>(`${path}/candidates?type=${type}&search=${encodeURIComponent(search)}&page=${page}`)

  return <div className='space-y-2 rounded border p-3'>
    <p className='font-medium'>{type === 'user' ? 'Authorized users' : 'Roles'}</p>
    <Input aria-label={`Search ${type === 'user' ? 'users' : 'roles'}`} value={search} onChange={e => { setSearch(e.target.value); setPage(1) }} disabled={busy} />
    {candidates.error && <p role='alert'>{candidates.error}</p>}
    {candidates.data?.data.map(candidate => <label key={candidate.id} className='flex gap-2 text-sm'><input type='checkbox' checked={selected.includes(candidate.id)} disabled={busy || (!selected.includes(candidate.id) && selected.length >= 100)} onChange={e => setSelected(e.target.checked ? [...selected, candidate.id] : selected.filter(id => id !== candidate.id))} />{candidate.label}</label>)}
    <Pager page={page} setPage={setPage} data={candidates.data} />
    <p className='text-sm'>{selected.length} selected, including selections on other pages.</p>
    <Button type='button' variant='outline' disabled={busy || selected.length === 0} onClick={() => setSelected([])}>Clear selection</Button>
  </div>
}

function PolicyEditor({ path, policy, refresh }: { path: string; policy: Policy; refresh: () => void }) {
  const [enabled, setEnabled] = useState(policy.enabled)
  const [users, setUsers] = useState(policy.user_ids)
  const [roles, setRoles] = useState(policy.role_ids)
  const [confirmed, setConfirmed] = useState(false)
  const [busy, setBusy] = useState(false)
  const [message, setMessage] = useState('')
  const weakening = policy.enabled && (!enabled || policy.user_ids.some(id => !users.includes(id)) || policy.role_ids.some(id => !roles.includes(id)))

  return <form className='space-y-3 rounded border p-3' onSubmit={async e => {
    e.preventDefault(); setBusy(true); setMessage('')

    try { const result = await api<{ status?: string; version?: number }>(`${path}/${policy.event}`, 'PUT', { enabled, channel: policy.channel, expected_version: policy.version, user_ids: users, role_ids: roles, confirm_risk: confirmed });

 setMessage(configurationSubmissionResult(result)); refresh() }
    catch (error) { setMessage(error instanceof Error ? error.message : String(error)) }
    finally { setBusy(false) }
  }}>
    <h4 className='font-medium'>{policy.label}</h4>
    <label className='flex gap-2'><input type='checkbox' checked={enabled} disabled={busy} onChange={e => { setEnabled(e.target.checked); setConfirmed(false) }} />Enable notification</label>
    <p className='text-sm text-muted-foreground'>Channel: {policy.channel === 'email' ? 'Email' : 'Unavailable channel'}. Notifications do not contain credentials or grant access.</p>
    <RecipientSelection path={path} type='user' selected={users} setSelected={ids => { setUsers(ids); setConfirmed(false) }} busy={busy} />
    <RecipientSelection path={path} type='role' selected={roles} setSelected={ids => { setRoles(ids); setConfirmed(false) }} busy={busy} />
    {weakening && <div className='rounded border p-3 space-y-2'><p>Reducing notification coverage may cause important account or permission changes to go unnoticed.</p><label className='flex gap-2'><input type='checkbox' checked={confirmed} onChange={e => setConfirmed(e.target.checked)} disabled={busy} />I understand and confirm this change.</label></div>}
    <Button type='submit' disabled={busy || (weakening && !confirmed) || (enabled && users.length + roles.length === 0)}>Save notification settings</Button>
    {message && <p role='alert'>{message}</p>}
  </form>
}

function BusinessSettings({ business }: { business: string }) {
  const path = `entities/${business}/notifications`
  const [revision, setRevision] = useState(0)
  const [event, setEvent] = useState('')
  const [page, setPage] = useState(1)
  const settings = usePage<{ events: Policy[]; channels: string[] }>(path, revision)
  const deliveries = usePage<Page<Delivery>>(`${path}/deliveries?page=${page}`, revision)
  const policy = settings.data?.events.find(p => p.event === event)

  return <div className='space-y-3'>
    {settings.error && <p role='alert'>{settings.error}</p>}
    <select aria-label='Notification event' className='w-full rounded border bg-background p-2' value={event} onChange={e => setEvent(e.target.value)}><option value=''>Choose event</option>{settings.data?.events.map(p => <option key={p.event} value={p.event}>{p.label}</option>)}</select>
    {policy && <PolicyEditor key={`${policy.event}:${policy.version}`} path={path} policy={policy} refresh={() => setRevision(v => v + 1)} />}
    <h4 className='font-medium'>Delivery history</h4><Button type='button' variant='outline' onClick={() => setRevision(v => v + 1)}>Refresh</Button>
    {deliveries.error && <p role='alert'>{deliveries.error}</p>}
    <p className='text-sm text-muted-foreground'>Sending records may have an unconfirmed transport outcome. Unconfirmed sends are not automatically replayed.</p>
    {deliveries.data?.data.map(d => <div className='text-sm' key={d.id}>{settings.data?.events.find(p => p.event === d.event)?.label ?? 'Business notification'} · {d.status} · {new Intl.DateTimeFormat('en-IN', { dateStyle: 'medium', timeStyle: 'short', timeZone: 'Asia/Kolkata' }).format(new Date(d.created_at))} IST</div>)}
    <Pager page={page} setPage={setPage} data={deliveries.data} />
  </div>
}

export function NotificationSettings({ initialBusiness }: { initialBusiness?: string } = {}) {
  const [entity, setEntity] = useState<Entity | null>(null)

  return <Card><CardHeader><CardTitle>Notification settings</CardTitle></CardHeader><CardContent className='space-y-3'><EntityPicker value={entity} onChange={setEntity} discoveryPath='authorization/notification-businesses' />{initialBusiness && <p className='text-sm text-muted-foreground'>Requested business context: {initialBusiness}. Select the matching authorized entity to load its settings.</p>}{entity && <BusinessSettings key={entity.id} business={entity.id} />}</CardContent></Card>
}
