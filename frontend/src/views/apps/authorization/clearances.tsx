'use client'

import { useRef, useState } from 'react'

import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { api, EntityPicker, Pager, usePage, toArray } from './client'
import type { Entity, Page } from './client'
import { accessChangeResult, clearanceBusinessesPath, clearanceListPath, clearancePath, clearanceProposal, clearanceRevokePath } from './scope-clearance-contract'
import type { ClearanceSource } from './scope-clearance-contract'
import { approvalResult } from './approval-contract'

type Candidate = { id: string; label: string }
type Grant = Candidate & { classification: string }
type RequestRow = { id: string; target_label: string | null; requester_code: string | null; beneficiary_codes: string[]; reason: string; stage: number; stage_count: number; expires_at: string | null; can_decide: boolean }

// Runtime guard: clearance grants and approval requests are authoritative array contracts; a
// malformed payload must render a controlled empty state rather than crash the panel.
// toArray() (SSOT client) returns null for a non-array, so a malformed success payload surfaces a
// controlled error instead of a misleading empty-success state.
const MALFORMED_RESPONSE = 'Malformed response received. The list could not be read; refresh before retrying. No decisions have been made.'

function malformedAlert(value: unknown) {
  return value !== undefined && !Array.isArray(value)
}

export function LiveClearancesApp({ initialEntity }: { initialEntity?: Entity } = {}) {
  const [source, setSource] = useState<ClearanceSource>('user')
  const [entity, setEntity] = useState<Entity | null>(initialEntity ?? null)
  const [busy, setBusy] = useState(false)

  return <Card>
    <CardHeader><CardTitle>Data clearance administration</CardTitle></CardHeader>
    <CardContent className='space-y-4'>
      <p className='text-sm text-muted-foreground'>Sensitive clearance is independent of roles, permissions and scope. Elevation follows the configured approval policy. Revocation is an immediate authorized restriction.</p>
      <label className='block text-sm'>Clearance source<select className='block w-full rounded border bg-background p-2' value={source} disabled={busy} onChange={e => { setSource(e.target.value as ClearanceSource); setEntity(null) }}><option value='user'>User clearance</option><option value='role'>Role clearance</option></select></label>
      <EntityPicker key={source} value={entity} onChange={setEntity} disabled={busy} discoveryPath={clearanceBusinessesPath(source)} />
      {entity && <ClearancePanel key={`${entity.id}:${source}`} entity={entity} source={source} busy={busy} setBusy={setBusy} />}
    </CardContent>
  </Card>
}

function ClearancePanel({ entity, source, busy, setBusy }: { entity: Entity; source: ClearanceSource; busy: boolean; setBusy: (value: boolean) => void }) {
  const [revision, setRevision] = useState(0)
  const [candidatePage, setCandidatePage] = useState(1)
  const [grantPage, setGrantPage] = useState(1)
  const [search, setSearch] = useState('')
  const [target, setTarget] = useState<Candidate | null>(null)
  const [reason, setReason] = useState('')
  const [revoke, setRevoke] = useState<Grant | null>(null)
  const [revokeReason, setRevokeReason] = useState('')
  const [message, setMessage] = useState('')
  const [failure, setFailure] = useState('')
  const submitting = useRef(false)
  const path = clearancePath(entity.id, source)
  const manager = entity.can_execute === true
  const candidates = usePage<Page<Candidate>>(manager ? clearanceListPath(entity.id, source, 'candidates', candidatePage, search) : null, revision)
  const grants = usePage<Page<Grant>>(manager ? clearanceListPath(entity.id, source, 'grants', grantPage) : null, revision)
  const queue = usePage<{ data: RequestRow[] }>(`${path}/approvals`, revision)

  async function run(action: () => Promise<string>) {
    if (submitting.current) return
    submitting.current = true; setBusy(true); setMessage(''); setFailure('')

    try { setMessage(await action()) } catch (e) { setFailure(e instanceof Error ? e.message : String(e)) }
    finally { setRevision(v => v + 1); submitting.current = false; setBusy(false) }
  }

  function submit() {
    if (!manager || !target || !reason.trim()) return
    void run(async () => {
      const result = await api<{ status: string }>(`${path}/requests`, 'POST', clearanceProposal(source, target.id, reason))

      setTarget(null); setReason('');

 return accessChangeResult(result.status)
    })
  }

  function remove() {
    if (!manager || !revoke || !revokeReason.trim()) return
    void run(async () => {
      const result = await api<{ revoked: boolean }>(clearanceRevokePath(entity.id, source, revoke.id), 'DELETE', { reason: revokeReason.trim() })

      setRevoke(null); setRevokeReason('');

 return result.revoked === true ? 'Clearance grant revoked.' : 'Unexpected response. Refresh before retrying.'
    })
  }

  return <div className='space-y-4'>
    <Button variant='outline' disabled={busy} onClick={() => setRevision(v => v + 1)}>Refresh</Button>
    {manager && <>
      <form className='space-y-2 rounded border p-3' onSubmit={e => { e.preventDefault(); submit() }}>
        <h3 className='font-medium'>Request Sensitive clearance</h3>
        <Input aria-label={source === 'user' ? 'Find user code' : 'Find role name'} placeholder={source === 'user' ? 'Search user code' : 'Search role name'} value={search} disabled={busy} maxLength={100} onChange={e => { setSearch(e.target.value); setCandidatePage(1); setTarget(null) }} />
        {candidates.error && <p role='alert'>{candidates.error}</p>}{candidates.loading && <p>Loading eligible targets…</p>}
        <label className='block text-sm'>Eligible target<select className='block w-full rounded border bg-background p-2' disabled={busy || candidates.loading} value={candidates.data?.data.some(row => row.id === target?.id) ? target?.id : ''} onChange={e => setTarget(candidates.data?.data.find(row => row.id === e.target.value) ?? null)}><option value=''>Choose target</option>{candidates.data?.data.map(row => <option key={row.id} value={row.id}>{row.label}</option>)}</select></label>
        {target && <p className='text-sm'>Selected: {target.label}</p>}
        <Pager page={candidatePage} setPage={value => { setCandidatePage(value); setTarget(null) }} data={candidates.data} />
        <label className='block text-sm'>Reason<Input required maxLength={1000} value={reason} disabled={busy} onChange={e => setReason(e.target.value)} /></label>
        <Button type='submit' disabled={busy || !target || !reason.trim()}>Request clearance</Button>
      </form>
      <section className='space-y-2 rounded border p-3'>
        <h3 className='font-medium'>Existing clearance grants</h3>
        {grants.loading && <p>Loading grants…</p>}{grants.error && <p role='alert'>{grants.error}</p>}{malformedAlert(grants.data?.data) && <p role='alert'>{MALFORMED_RESPONSE}</p>}
        {toArray<Grant>(grants.data?.data)?.length === 0 && <p>No grants.</p>}
        {toArray<Grant>(grants.data?.data)?.map(row => <div className='flex flex-wrap items-center justify-between gap-2 border-b pb-2' key={row.id}><span>{row.label} · {row.classification === 'sensitive' ? 'Sensitive' : 'Normal'}</span><Button variant='outline' size='sm' disabled={busy} onClick={() => { setRevoke(row); setRevokeReason('') }}>Revoke grant</Button></div>)}
        <Pager page={grantPage} setPage={setGrantPage} data={grants.data} />
        {revoke && <form className='space-y-2 border-t pt-3' onSubmit={e => { e.preventDefault(); remove() }}><p>Revoke the {source} clearance grant for {revoke.label}? Other independently granted clearance may remain effective.</p><Input aria-label='Revocation reason' required maxLength={1000} disabled={busy} value={revokeReason} onChange={e => setRevokeReason(e.target.value)} /><Button variant='destructive' type='submit' disabled={busy || !revokeReason.trim()}>Confirm revocation</Button> <Button variant='outline' type='button' disabled={busy} onClick={() => setRevoke(null)}>Cancel</Button></form>}
      </section>
    </>}
    <section className='space-y-2 rounded border p-3'>
      <h3 className='font-medium'>Clearance approval requests</h3>
      {queue.loading && <p>Loading requests…</p>}{queue.error && <p role='alert'>{queue.error}</p>}{malformedAlert(queue.data?.data) && <p role='alert'>{MALFORMED_RESPONSE}</p>}
      {toArray<RequestRow>(queue.data?.data)?.length === 0 && <p>No pending requests.</p>}
      {toArray<RequestRow>(queue.data?.data)?.map(row => <div className='space-y-2 rounded border p-3' key={row.id}>
        <h4 className='font-medium'>{row.target_label ?? 'Unavailable target'} · Sensitive clearance</h4>
        <p className='text-sm'>Requested by {row.requester_code ?? 'Unavailable user'} · Stage {row.stage + 1}/{row.stage_count}</p>
        <p className='text-sm'>Beneficiaries: {row.beneficiary_codes.join(', ') || 'None'}</p><p className='text-sm break-words'>Reason: {row.reason}</p>{row.expires_at && <p className='text-sm'>Expires: {row.expires_at}</p>}
        {(['approve', 'reject'] as const).map(decision => <Button key={decision} className='mr-2' variant={decision === 'reject' ? 'destructive' : 'default'} disabled={busy || row.can_decide !== true} onClick={() => { if (row.can_decide === true) void run(async () => approvalResult((await api<{ status: string }>(`${path}/approvals/${encodeURIComponent(row.id)}/decision`, 'POST', { decision })).status)) }}>{decision === 'approve' ? 'Approve' : 'Reject'}</Button>)}
        {!row.can_decide && <p className='text-sm text-muted-foreground'>Read only. You are not an eligible reviewer for this stage.</p>}
      </div>)}
    </section>
    {failure && <p role='alert'>{failure}</p>}<p role='status'>{message}</p>
  </div>
}
