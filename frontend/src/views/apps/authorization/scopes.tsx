'use client'

import { useRef, useState } from 'react'

import { Card, CardHeader, CardTitle, CardContent } from '@/components/ui/card'
import { Input } from '@/components/ui/input'
import { Button } from '@/components/ui/button'
import { api, EntityPicker, Pager, usePage } from './client'
import type { Entity, Page } from './client'
import { scopeProposal, accessChangeResult } from './scope-clearance-contract'
import type { ScopeProfile } from './scope-clearance-contract'
import { approvalResult } from './approval-contract'

type ScopeData = { profile: ScopeProfile; eligible_entities: Entity[]; can_assign_future: boolean }
type Change = { id: string; user_code: string; requester_code: string; payload: ScopeProfile & { reason: string }; stage: number; stage_count: number; expires_at: string | null; can_decide: boolean }

export function LiveScopesApp({ initialCode }: { initialCode?: string } = {}) {
  const [input, setInput] = useState(initialCode ?? '')
  const [code, setCode] = useState(initialCode ?? '')
  const [revision, setRevision] = useState(0)
  const [busy, setBusy] = useState(false)
  const [message, setMessage] = useState('')
  const { data, error, loading } = usePage<ScopeData>(code ? `authorization/scopes/users/${encodeURIComponent(code)}` : null, revision)
  const refresh = () => setRevision(v => v + 1)

  return <div className='space-y-4'>
    <Card><CardHeader><CardTitle>Assigned scope</CardTitle></CardHeader><CardContent className='space-y-4'>
      <form className='flex gap-2' onSubmit={e => { e.preventDefault(); setMessage(''); setCode(input); refresh() }}>
        <Input aria-label='User code' placeholder='AA0000' maxLength={6} value={input} disabled={busy} onChange={e => setInput(e.target.value.toUpperCase())} />
        <Button type='submit' disabled={busy || !/^[A-Z]{2}[0-9]{4}$/.test(input)}>Load user</Button>
      </form>
      {loading && <p>Loading…</p>}{error && <p role='alert'>{error}</p>}
      {data && <Editor key={`${code}:${revision}`} code={code} data={data} busy={busy} setBusy={setBusy} refresh={refresh} setMessage={setMessage} />}
      <p role='status'>{message}</p>
    </CardContent></Card>
    <ScopeQueue busy={busy} setBusy={setBusy} revision={revision} refresh={refresh} />
  </div>
}

function Editor({ code, data, busy, setBusy, refresh, setMessage }: { code: string; data: ScopeData; busy: boolean; setBusy: (v: boolean) => void; refresh: () => void; setMessage: (message: string) => void }) {
  const [profile, setProfile] = useState(data.profile)
  const [reason, setReason] = useState('')
  const [failure, setFailure] = useState('')
  const submitting = useRef(false)
  const change = (field: 'targets' | 'exclusions' | 'kinds', value: string) => setProfile(p => ({ ...p, [field]: p[field].includes(value) ? p[field].filter(v => v !== value) : [...p[field], value] }))

  async function run(action: () => Promise<string>) {
    if (busy || submitting.current || !reason.trim()) return
    submitting.current = true; setBusy(true); setFailure(''); setMessage('')

    try { setMessage(await action()); refresh() }
    catch (e) { setFailure(e instanceof Error ? e.message : String(e)) }
    finally { submitting.current = false; setBusy(false) }
  }

  function submit() {
    void run(async () => accessChangeResult((await api<{ status: string }>(`authorization/scopes/users/${encodeURIComponent(code)}/changes`, 'POST', scopeProposal(profile, reason))).status))
  }

  function exclude(id: string) {
    void run(async () => {
      const result = await api<{ excluded: boolean }>(`authorization/scopes/users/${encodeURIComponent(code)}/exclude`, 'POST', { business_id: id, expected_version: profile.version, reason: reason.trim() })

      return result.excluded === true ? 'Scope exclusion applied.' : 'Unexpected response. Refresh before retrying.'
    })
  }

  return <div className='space-y-3'>
    <p>User {code} · Profile version {profile.version}</p>
    <p className='text-sm text-muted-foreground'>Scope does not grant permissions. Configured reviewers are selected by the approval policy, not the requester.</p>
    <label className='block text-sm'>Scope selector<select className='block w-full rounded border bg-background p-2' value={profile.selector} disabled={busy} onChange={e => setProfile(p => ({ ...p, selector: e.target.value }))}>{[['self', 'Account anchor only'], ['selected', 'Selected entities'], ['snapshot', 'Current eligible entities (snapshot)'], ['future', 'Current and future eligible entities']].map(([value, label]) => <option key={value} value={value} disabled={value === 'future' && !data.can_assign_future}>{label}</option>)}</select></label>
    {profile.selector === 'future' && <div className='flex flex-wrap gap-3'>{['Organization','Distributor','Shop'].map(kind => <label key={kind}><input type='checkbox' disabled={busy || !data.can_assign_future} checked={profile.kinds.includes(kind)} onChange={() => change('kinds', kind)} /> {kind}</label>)}</div>}
    <label className='block text-sm'>Reason<Input maxLength={1000} disabled={busy} value={reason} onChange={e => setReason(e.target.value)} /></label>
    {data.eligible_entities.map(entity => <div className='flex flex-wrap items-center gap-3 rounded border p-2' key={entity.id}>
      <span>{entity.professional_name} ({entity.kind})</span>
      {profile.selector === 'selected' && <label><input type='checkbox' disabled={busy} checked={profile.targets.includes(entity.id)} onChange={() => change('targets', entity.id)} /> Include</label>}
      <label><input type='checkbox' disabled={busy} checked={profile.exclusions.includes(entity.id)} onChange={() => change('exclusions', entity.id)} /> Exclude</label>
      <Button variant='outline' size='sm' disabled={busy || !reason.trim()} onClick={() => exclude(entity.id)}>Exclude immediately</Button>
    </div>)}
    {Array.from(new Set([...profile.targets, ...profile.exclusions])).filter(id => !data.eligible_entities.some(entity => entity.id === id)).map(id => <div key={id} className='space-y-2 rounded border p-2 text-sm'>
      <p>Retained entity outside current eligible selection: {id}</p>
      {profile.targets.includes(id) && <Button size='sm' variant='outline' disabled={busy} onClick={() => change('targets', id)}>Remove retained target</Button>}
      {profile.exclusions.includes(id) && <Button size='sm' variant='outline' disabled={busy} onClick={() => change('exclusions', id)}>Remove retained exclusion in proposal</Button>}
    </div>)}
    <Button disabled={busy || !reason.trim() || (profile.selector === 'future' && (!data.can_assign_future || profile.kinds.length === 0))} onClick={submit}>Request scope change</Button>
    {failure && <p role='alert'>{failure}</p>}
  </div>
}

function ScopeQueue({ busy, setBusy, revision, refresh }: { busy: boolean; setBusy: (v: boolean) => void; revision: number; refresh: () => void }) {
  const [entity, setEntity] = useState<Entity | null>(null)
  const [page, setPage] = useState(1)
  const [message, setMessage] = useState('')
  const [failure, setFailure] = useState('')
  const submitting = useRef(false)
  const path = entity ? `authorization/scopes/entities/${encodeURIComponent(entity.id)}/approvals` : null
  const { data, error, loading } = usePage<Page<Change>>(path ? `${path}?page=${page}` : null, revision)

  async function decide(row: Change, decision: 'approve' | 'reject') {
    if (!path || busy || submitting.current || row.can_decide !== true) return
    submitting.current = true; setBusy(true); setMessage(''); setFailure('')

    try { setMessage(approvalResult((await api<{ status: string }>(`${path}/${encodeURIComponent(row.id)}`, 'POST', { decision })).status)) }
    catch (e) { setFailure(e instanceof Error ? e.message : String(e)) }
    finally { refresh(); submitting.current = false; setBusy(false) }
  }

  return <Card><CardHeader><CardTitle>Scope approvals</CardTitle></CardHeader><CardContent className='space-y-3'>
    <EntityPicker discoveryPath='authorization/scopes/anchors' value={entity} disabled={busy} onChange={v => { setEntity(v); setPage(1); setMessage(''); setFailure('') }} />
    <Button variant='outline' disabled={busy || !entity} onClick={refresh}>Refresh</Button>
    {loading && <p>Loading requests…</p>}{error && <p role='alert'>{error}</p>}{data?.data.length === 0 && <p>No pending requests.</p>}
    {data?.data.map(row => <div key={row.id} className='rounded border p-3 space-y-2'>
      <p>{row.user_code} · Requested by {row.requester_code} · Stage {row.stage + 1}/{row.stage_count}</p>
      <p>Reason: {row.payload.reason}</p><p>Selector: {row.payload.selector}; kinds: {row.payload.kinds.join(', ') || 'None'}</p>
      <p className='text-sm break-all'>Target entity IDs: {row.payload.targets.join(', ') || 'None'}</p><p className='text-sm break-all'>Excluded entity IDs: {row.payload.exclusions.join(', ') || 'None'}</p>
      {row.expires_at && <p>Expires: {row.expires_at}</p>}
      <Button disabled={busy || row.can_decide !== true} onClick={() => void decide(row, 'approve')}>Approve</Button> <Button variant='destructive' disabled={busy || row.can_decide !== true} onClick={() => void decide(row, 'reject')}>Reject</Button>
      {!row.can_decide && <p className='text-sm text-muted-foreground'>Read only. You are not an eligible reviewer for this stage.</p>}
    </div>)}
    {entity && <Pager page={page} setPage={setPage} data={data} />}{failure && <p role='alert'>{failure}</p>}<p role='status'>{message}</p>
  </CardContent></Card>
}
