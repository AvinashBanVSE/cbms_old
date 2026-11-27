'use client'

import { useState } from 'react'

import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { api, usePage } from './client'
import type { Entity, Page } from './client'
import { permissionNames } from './access-operation-contract'
import { denyAdministrationPath, denyCandidatesPath, denyExceptionPath, denyExceptionRowPath, denyExpiryPath, denyRowPath } from './restriction-contract'
import type { DenyExceptionRow, DenyRow } from './restriction-contract'

type Candidate = { id: string; label: string }
type RoleCatalogue = { data: string[]; labels: Record<string, string>; deniable: string[]; inactive: string[] }

function restrictionResult(result: { status?: string }): string {
  switch (result.status) {
    case 'pending': return 'Submitted for independent review.'
    case 'executed': return 'Applied.'
    case 'invalidated': return 'Request invalidated. No change applied.'
    default: return `Server returned status: ${result.status ?? 'unknown'}. Refresh before continuing.`
  }
}

function futureExpiry(value: string): boolean {
  return value !== '' && !Number.isNaN(new Date(value).getTime()) && new Date(value).getTime() > Date.now()
}

// AUTH-15: the manager's restriction administration. Each write goes through the central
// restriction writer, so creation/removal/expiry/exception may land in independent review or
// execute directly depending on the configured policy — the component never decides authority itself.
export function RestrictionAdministration({ entity, catalogue, busy, setBusy }: { entity: Entity; catalogue?: RoleCatalogue; busy: boolean; setBusy: (value: boolean) => void }) {
  const labels = catalogue?.labels ?? {}
  const business = entity.id
  const [revision, setRevision] = useState(0)
  const denials = usePage<Page<DenyRow>>(denyAdministrationPath(business), revision)
  const exceptions = usePage<Page<DenyExceptionRow>>(denyExceptionPath(business), revision)
  const [message, setMessage] = useState('')
  const [selected, setSelected] = useState<string | null>(null)
  const [reason, setReason] = useState('')
  const [expiry, setExpiry] = useState('')
  const [scope, setScope] = useState<'record' | 'selector'>('record')
  const [targetId, setTargetId] = useState('')
  const [targetIds, setTargetIds] = useState('')

  // Initial Direct Deny creation operates on an eligible user who does not already hold a deny
  // for the chosen action; it is a separate surface from managing an existing deny row.
  const [createPage, setCreatePage] = useState(1)
  const [createSearch, setCreateSearch] = useState('')
  const [createTarget, setCreateTarget] = useState<Candidate | null>(null)
  const [createAction, setCreateAction] = useState('')
  const [createReason, setCreateReason] = useState('')
  const candidates = usePage<Page<Candidate>>(denyCandidatesPath(business, createPage, createSearch), revision)

  function refresh() { setRevision(value => value + 1) }

  function select(id: string | null) { setSelected(id); setReason(''); setExpiry(''); setTargetId(''); setTargetIds('') }

  // Initial Direct Deny creation: only offered for an eligible user with no existing deny row for
  // the chosen action. If a row already exists the backend rejects it and the existing-row
  // management surface is the correct path.
  function createDeny() {
    if (!createTarget || !createAction || !createReason.trim() || createClash()) return

    void run(async () => {
      await api<{ id?: string; denied?: boolean }>(denyAdministrationPath(business), 'POST', {
        user_id: createTarget.id, action: createAction, reason: createReason.trim(),
      })

      setCreateTarget(null); setCreateAction(''); setCreateReason('')

      return { status: 'executed' }
    })
  }

  // Creation is for a user who does not already hold this restriction; a duplicate belongs to the
  // existing-row management surface below, and the backend enforces the same invariant.
  function createClash(): boolean {
    if (!createTarget || !createAction) return false

    if (!denials.data?.data.some(row => row.user_id === createTarget.id && row.action === createAction)) return false

    setMessage('That user already has this restriction. Manage the existing restriction instead.')

    return true
  }

  async function run(operation: () => Promise<{ status?: string }>) {
    setBusy(true); setMessage('')

    try { setMessage(restrictionResult(await operation())) ; refresh() }
    catch (error) { setMessage(error instanceof Error ? error.message : String(error)) }
    finally { setBusy(false) }
  }

  function removeDeny(deny: DenyRow) {
    if (!reason.trim()) return
    void run(() => api<{ status?: string }>(denyRowPath(business, deny.id), 'DELETE', { reason: reason.trim() }))
  }

  function scheduleExpiry(deny: DenyRow) {
    if (!reason.trim() || !futureExpiry(expiry)) return
    void run(() => api<{ status?: string }>(denyExpiryPath(business, deny.id), 'POST', { reason: reason.trim(), expires_at: new Date(expiry).toISOString() }))
  }

  function requestException(deny: DenyRow) {
    const body = scope === 'record'
      ? { user_id: deny.user_id, action: deny.action, scope, target_id: targetId.trim(), reason: reason.trim(), expected_version: 0 }
      : { user_id: deny.user_id, action: deny.action, scope, selector: 'selected' as const, target_ids: targetIds.split(',').map(id => id.trim()).filter(Boolean), reason: reason.trim(), expected_version: 0 }

    void run(() => api<{ status?: string }>(denyExceptionPath(business), 'POST', body))
  }

  return <div className='space-y-4 rounded-md border p-4'>
    <h3 className='font-medium'>Restrictions · exceptions and expiry</h3>
    <p className='text-sm text-muted-foreground'>Waivers apply only to an existing restriction. Removal and expiry go through independent review when policy requires it.</p>
    {message && <p role='status'>{message}</p>}
    {denials.error && <p role='alert'>{denials.error}</p>}

    <fieldset className='space-y-2 rounded border p-3' disabled={busy}>
      <legend className='text-sm font-medium'>Create a Direct Deny</legend>
      <p className='text-sm text-muted-foreground'>Apply a new restriction to an eligible user who does not already hold one for the chosen permission.</p>
      <label className='block text-sm'>Find eligible user
        <Input aria-label='Find user code' placeholder='Search user code' maxLength={100} value={createSearch} disabled={busy}
          onChange={e => { setCreateSearch(e.target.value); setCreatePage(1); setCreateTarget(null) }} />
      </label>
      {candidates.error && <p role='alert'>{candidates.error}</p>}{candidates.loading && <p>Loading eligible users…</p>}
      <label className='block text-sm'>Eligible user
        <select className='block w-full rounded border bg-background p-2' disabled={busy || candidates.loading}
          value={candidates.data?.data.some(row => row.id === createTarget?.id) ? createTarget?.id : ''}
          onChange={e => setCreateTarget(candidates.data?.data.find(row => row.id === e.target.value) ?? null)}>
          <option value=''>Choose user</option>
          {candidates.data?.data.map(row => <option key={row.id} value={row.id}>{row.label}</option>)}
        </select>
      </label>
      <label className='block text-sm'>Permission
        <select className='block w-full rounded border bg-background p-2' disabled={busy} value={createAction} onChange={e => setCreateAction(e.target.value)}>
          <option value=''>Choose permission</option>
          {(catalogue?.deniable ?? []).map(action => <option key={action} value={action}>{labels[action] ?? action}{catalogue?.inactive.includes(action) ? ' (Inactive · retained)' : ''}</option>)}
        </select>
      </label>
      <label className='block text-sm'>Restriction reason
        <Input maxLength={1000} disabled={busy} value={createReason} onChange={e => setCreateReason(e.target.value)} />
      </label>
      <Button type='button' size='sm' disabled={busy || !createTarget || !createAction || !createReason.trim()} onClick={createDeny}>Create restriction</Button>
    </fieldset>

    <div className='space-y-2'>{denials.data?.data.length === 0 && <p className='text-sm'>No active restrictions on this business.</p>}
      {denials.data?.data.map(deny => <div key={deny.id} className='space-y-2 rounded border p-3 text-sm'>
        <p>{deny.user_code} · {permissionNames([deny.action], labels)}</p>
        <p className='text-muted-foreground'>Reason: {deny.reason}{deny.expires_at ? ` · Expires ${deny.expires_at}` : ' · No expiry'}</p>
        <div className='flex flex-wrap gap-2'><Button variant='outline' size='sm' disabled={busy} onClick={() => select(selected === deny.id ? null : deny.id)}>Manage</Button></div>
        {selected === deny.id && <div className='space-y-2 border-t pt-3'>
          <label className='block text-sm'>Reason<Input maxLength={1000} disabled={busy} value={reason} onChange={e => setReason(e.target.value)} /></label>

          <div className='flex flex-wrap items-end gap-2'>
            <Button variant='destructive' size='sm' disabled={busy || !reason.trim()} onClick={() => removeDeny(deny)}>Request removal</Button>
          </div>

          <fieldset className='space-y-2' disabled={busy}>
            <legend className='text-sm font-medium'>Schedule expiry</legend>
            <label className='block text-sm'>Expires at<Input type='datetime-local' disabled={busy} value={expiry} onChange={e => setExpiry(e.target.value)} /></label>
            <Button type='button' variant='outline' size='sm' disabled={busy || !reason.trim() || !futureExpiry(expiry)} onClick={() => scheduleExpiry(deny)}>Schedule expiry</Button>
          </fieldset>

          <fieldset className='space-y-2' disabled={busy}>
            <legend className='text-sm font-medium'>Request a narrower-context exception</legend>
            <label className='block text-sm'>Waiver scope
              <select className='block w-full rounded border bg-background p-2' disabled={busy} value={scope} onChange={e => setScope(e.target.value as 'record' | 'selector')}>
                <option value='record'>Single record</option>
                <option value='selector'>Selected records</option>
              </select>
            </label>
            {scope === 'record'
              ? <label className='block text-sm'>Mapping record<Input maxLength={64} disabled={busy} value={targetId} onChange={e => setTargetId(e.target.value)} placeholder='Record identifier' /></label>
              : <label className='block text-sm'>Mapping records (comma separated)<Input maxLength={6400} disabled={busy} value={targetIds} onChange={e => setTargetIds(e.target.value)} placeholder='Record identifiers' /></label>}
            <Button type='button' variant='outline' size='sm' disabled={busy || !reason.trim() || (scope === 'record' ? !targetId.trim() : targetIds.split(',').every(id => !id.trim()))} onClick={() => requestException(deny)}>Request exception</Button>
          </fieldset>
        </div>}
      </div>)}
    </div>

    <div className='space-y-2'>
      <h4 className='text-sm font-medium'>Active exceptions</h4>
      {exceptions.data?.data.length === 0 && <p className='text-sm text-muted-foreground'>No exceptions on this business.</p>}
      {exceptions.data?.data.map(exception => <ExceptionRow key={exception.id} business={business} exception={exception} labels={labels} busy={busy} onDone={message => { setMessage(message); refresh() }} />)}
    </div>
  </div>
}

function ExceptionRow({ business, exception, labels, busy, onDone }: { business: string; exception: DenyExceptionRow; labels: Record<string, string>; busy: boolean; onDone: (message: string) => void }) {
  const [reason, setReason] = useState('')
  const [working, setWorking] = useState(false)

  async function revoke() {
    setWorking(true)

    try {
      await api(denyExceptionRowPath(business, exception.id), 'DELETE', { reason: reason.trim() })
      onDone('Exception revoked.')
    } catch (error) {
      onDone(error instanceof Error ? error.message : String(error))
    } finally {
      setWorking(false)
    }
  }

  return <div className='space-y-2 rounded border p-2 text-sm'>
    <p>{permissionNames([exception.action], labels)} · {exception.scope === 'record' ? 'Record waiver' : 'Selected-records waiver'}{exception.expires_at ? ` · Expires ${exception.expires_at}` : ''}{exception.active ? '' : ' · Inactive'}</p>
    <div className='flex flex-wrap items-center gap-2'>
      <label className='flex-1 text-sm'>Revocation reason<Input maxLength={1000} disabled={busy || working} value={reason} onChange={e => setReason(e.target.value)} /></label>
      <Button variant='outline' size='sm' disabled={busy || working || !reason.trim()} onClick={() => void revoke()}>Revoke exception</Button>
    </div>
  </div>
}
