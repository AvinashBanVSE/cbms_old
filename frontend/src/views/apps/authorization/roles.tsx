'use client'

import { useState } from 'react'

import { Card, CardHeader, CardTitle, CardContent } from '@/components/ui/card'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { api, EntityPicker, Pager, usePage } from './client'
import type { Entity, Page } from './client'

import { LocalApprovalPolicies } from './permissions'
import { AccessOperations } from './access-operations'
import { NotificationSettings } from './notification-settings'

type Role = { id: string; name: string; version: number; archived: boolean; actions: string[]; grant_actions: string[] }
type Catalogue = { data: string[]; removable: string[]; can_set_grant_limits: boolean; labels: Record<string, string>; inactive: string[] }

export function LiveRolesApp({ initialEntity }: { initialEntity?: Entity } = {}) {
  const [entity, setEntity] = useState<Entity | null>(initialEntity ?? null)
  const [busy, setBusy] = useState(false)

  return <div className='space-y-4'><Card><CardHeader><CardTitle>Entity roles</CardTitle></CardHeader><CardContent className='space-y-4'><EntityPicker value={entity} onChange={setEntity} disabled={busy} />{entity && <RoleEditor key={entity.id} entity={entity} busy={busy} setBusy={setBusy} />}</CardContent></Card><LocalApprovalPolicies /><NotificationSettings /><Card><CardContent className='space-y-4'><AccessOperations /></CardContent></Card></div>
}

function RoleEditor({ entity, busy, setBusy }: { entity: Entity; busy: boolean; setBusy: (value: boolean) => void }) {
  const path = `entities/${entity.id}/roles`
  const [page, setPage] = useState(1)
  const [revision, setRevision] = useState(0)
  const roles = usePage<Page<Role>>(`${path}?page=${page}`, revision)
  const catalogue = usePage<Catalogue>(`${path}/catalogue`, revision)
  const [role, setRole] = useState<Role | null>(null)
  const [name, setName] = useState('')
  const [actions, setActions] = useState<string[]>([])
  const [limits, setLimits] = useState<string[]>([])
  const [code, setCode] = useState('')
  const [reason, setReason] = useState('')
  const [emergency, setEmergency] = useState(false)
  const [message, setMessage] = useState('')
  const [assignmentPage, setAssignmentPage] = useState(1)
  const assignments = usePage<Page<{ code: string }>>(role ? `${path}/${role.id}/assignments?page=${assignmentPage}` : null, revision)
  const [source, setSource] = useState<Entity | null>(null)
  const [sourcePage, setSourcePage] = useState(1)
  const sourceRoles = usePage<Page<Role>>(source ? `entities/${source.id}/roles?page=${sourcePage}` : null, revision)
  const [sourceRole, setSourceRole] = useState<Role | null>(null)

  function select(r: Role | null) { setRole(r); setName(r?.name ?? ''); setActions(r?.actions ?? []); setLimits(r?.grant_actions ?? []); setAssignmentPage(1); setEmergency(false) }

  async function execute(operation: () => Promise<unknown>, reset = false) {
    setBusy(true); setMessage('')

    try { const result = await operation() as { status?: string };

 setMessage(result?.status === 'pending' ? 'Submitted for approval.' : 'Saved.'); if (reset) select(null); setRevision(v => v + 1) }
    catch (error) { setMessage(error instanceof Error ? error.message : String(error)) }
    finally { setBusy(false) }
  }

  const membershipFrozen = role !== null && [...role.actions, ...role.grant_actions].some(action => catalogue.data?.inactive.includes(action))

  function canToggle(action: string, selected: string[], original: string[]) {
    if (busy || !catalogue.data || catalogue.data.inactive.includes(action)) return false
    if (selected.includes(action)) return !original.includes(action) || catalogue.data.removable.includes(action)

    return original.includes(action) || catalogue.data.data.includes(action)
  }

  function toggle(list: string[], action: string, update: (v: string[]) => void) { update(list.includes(action) ? list.filter(a => a !== action) : [...list, action]) }

  return <div className='space-y-4'>
    {(roles.error || catalogue.error) && <p role='alert'>{roles.error || catalogue.error}</p>}
    <div className='flex flex-wrap gap-2'><Button variant='outline' disabled={busy} onClick={() => select(null)}>New role</Button>{roles.data?.data.map(r => <Button key={r.id} variant={role?.id === r.id ? 'default' : 'outline'} disabled={busy || r.archived} onClick={() => select(r)}>{r.name}</Button>)}</div><Pager page={page} setPage={setPage} data={roles.data} />
    <form className='space-y-3 rounded-md border p-4' onSubmit={e => { e.preventDefault(); void execute(() => api(role ? `${path}/${role.id}` : path, role ? 'PUT' : 'POST', { name, actions, grant_actions: limits, ...(role ? { expected_version: role.version } : {}) }), true) }}>
      <h3 className='font-medium'>{role ? 'Edit role' : 'Create role'}</h3><label>Role name<Input required maxLength={100} value={name} disabled={busy} onChange={e => setName(e.target.value)} /></label>
      <div className='grid gap-2 md:grid-cols-2'>{[...new Set([...(catalogue.data?.data ?? []), ...actions, ...limits, ...(role?.actions ?? []), ...(role?.grant_actions ?? [])])].sort().map(action => <div key={action} className='rounded border p-2 text-sm'><label className='flex gap-2'><input type='checkbox' checked={actions.includes(action)} disabled={!canToggle(action, actions, role?.actions ?? [])} onChange={() => toggle(actions, action, setActions)} />{catalogue.data?.labels?.[action] ?? 'Unavailable permission'}{catalogue.data?.inactive.includes(action) && <span className='text-muted-foreground'>(Inactive · retained)</span>}</label>{catalogue.data?.can_set_grant_limits && <label className='flex gap-2'><input type='checkbox' checked={limits.includes(action)} disabled={!canToggle(action, limits, role?.grant_actions ?? [])} onChange={() => toggle(limits, action, setLimits)} />May grant</label>}</div>)}</div>
      <Button type='submit' disabled={busy || !catalogue.data || !name.trim()}>Save role</Button>
    </form>
    {role && <div className='space-y-3 rounded-md border p-4'><h3 className='font-medium'>Assignments · {role.name}</h3>{membershipFrozen && <p className='text-sm text-muted-foreground'>Role assignments and removals are paused while a permission is inactive. Other eligible permissions can still be edited.</p>}<p className='text-sm'>Current users: {assignments.data?.data.map(u => u.code).join(', ') || 'None'}</p><Pager page={assignmentPage} setPage={setAssignmentPage} data={assignments.data} /><label>User code<Input value={code} onChange={e => setCode(e.target.value.toUpperCase())} placeholder='AA0000' maxLength={6} /></label><p className='text-sm text-muted-foreground'>Reviewers are determined by the configured approval policy.</p><Button disabled={busy || !catalogue.data || membershipFrozen || !/^[A-Z]{2}[0-9]{4}$/.test(code)} onClick={() => void execute(() => api(`${path}/${role.id}/assign`, 'POST', { code, expected_version: role.version }))}>Assign</Button><label>Revocation reason<Input maxLength={1000} value={reason} onChange={e => setReason(e.target.value)} /></label><label className='flex items-center gap-2 text-sm'><input type='checkbox' checked={emergency} onChange={e => setEmergency(e.target.checked)} disabled={busy} /> Emergency restriction — immediate, reasoned and audited</label><Button variant='destructive' disabled={busy || !catalogue.data || membershipFrozen || !reason.trim() || !code} onClick={() => void execute(() => api(`${path}/${role.id}/revoke`, 'POST', { code, reason, emergency }).finally(() => setEmergency(false)))}>{emergency ? 'Restrict immediately' : 'Revoke assignment'}</Button></div>}
    <div className='space-y-2 rounded-md border p-4'><h3 className='font-medium'>Copy independent role template</h3><EntityPicker value={source} disabled={busy} onChange={v => { setSource(v); setSourceRole(null); setSourcePage(1) }} /><select aria-label='Source role' className='w-full rounded border bg-background p-2' value={sourceRole?.id ?? ''} onChange={e => setSourceRole(sourceRoles.data?.data.find(r => r.id === e.target.value) ?? null)}><option value=''>Select role</option>{sourceRoles.data?.data.filter(r => !r.archived).map(r => <option key={r.id} value={r.id}>{r.name}</option>)}</select><Pager page={sourcePage} setPage={setSourcePage} data={sourceRoles.data} /><Button disabled={busy || !source || !sourceRole || !name.trim()} onClick={() => { if (source && sourceRole) void execute(() => api(`${path}/copy`, 'POST', { source_business: source.id, source_role: sourceRole.id, name, expected_version: sourceRole.version }), true) }}>Copy using role name above</Button></div>
    <p role='status'>{message}</p>
  </div>
}
