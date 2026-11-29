'use client'

import { useRef, useState } from 'react'

import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { api, EntityPicker, Pager, ReviewerCandidatePicker, splitCodes, usePage, toArray } from './client'
import type { Entity, Page } from './client'

type Lifecycle = { state: string; version: number; allowed_transitions: string[] }
type Stage = { reviewers: string[]; reviewer_roles: string[]; required: number }
type Policy = { target_state: string; version: number; stages: Stage[]; expiry_minutes: number | null }
type LifecycleRequest = { id: string; request_kind: 'transition' | 'policy_change'; reason: string; target_state: string; can_decide: boolean; expires_at: string | null; proposed_policy?: { expiry: number | null }; proposed_stages?: Stage[]; cancel_pending?: boolean; stage?: number; policy_version?: number; risk_confirmed?: boolean; can_withdraw: boolean }

type SubmitRequest = (path: string, body: unknown, messageFor: (result: { status?: string }) => string) => Promise<boolean>

function LifecycleRequestRow({ row, busy, base, submitRequest }: { row: LifecycleRequest; busy: boolean; base: string; submitRequest: SubmitRequest }) {
  return <div className='space-y-2 rounded border p-3 text-sm'>
    <p className='font-medium'>{row.request_kind === 'policy_change' ? 'Approval policy change' : 'Business status change'} · {row.target_state}</p>
    <p>{row.reason}</p>{row.expires_at && <p>Expires: {row.expires_at}</p>}
    <p>Review stage: {(row.stage ?? 0) + 1}</p>
    {row.proposed_policy && <div><p>Policy version: {row.policy_version}; expiry: {row.proposed_policy.expiry ?? 'None'} minutes. {row.cancel_pending ? 'Cancel pending transitions.' : ''} {row.risk_confirmed ? 'Security impact confirmed.' : ''}</p>
      {row.proposed_stages?.length === 0 && <p>No transition approval required.</p>}
      {row.proposed_stages?.map((stage, index) => <p key={index}>Stage {index + 1}: {stage.required} required; users: {stage.reviewers.join(', ') || 'None'}; roles: {stage.reviewer_roles.join(', ') || 'None'}</p>)}
    </div>}
    <div className='flex flex-wrap gap-2'>
      {row.can_decide && (['approve', 'reject'] as const).map(decision => <Button key={decision} type='button' variant={decision === 'approve' ? 'default' : 'outline'} disabled={busy} onClick={() => void submitRequest(`${base}/closure-approvals/${encodeURIComponent(row.id)}`, { decision }, result => result.status === 'pending' ? 'Vote recorded; further approval required.' : `Request ${result.status}.`)}>{decision === 'approve' ? 'Approve' : 'Reject'}</Button>)}
      {row.can_withdraw && <Button type='button' variant='outline' disabled={busy} onClick={() => void submitRequest(`${base}/closure-approvals/${encodeURIComponent(row.id)}`, { decision: 'withdraw' }, () => 'Request withdrawn.')}>Withdraw</Button>}
    </div>
  </div>
}

// Runtime guard: the closure-approval inbox is an authoritative array contract; a malformed payload
// must render a controlled empty state rather than crash the lifecycle screen.
// toArray() (SSOT client) returns null for a non-array, so a malformed success payload surfaces a
// controlled error instead of a misleading empty-success state.
const MALFORMED_RESPONSE = 'Malformed response received. The list could not be read; refresh before retrying. No decisions have been made.'

function malformedAlert(value: unknown) {
  return value !== undefined && !Array.isArray(value)
}

export function BusinessLifecycleSettings({ initialEntity }: { initialEntity?: Entity } = {}) {
  const [entity, setEntity] = useState<Entity | null>(initialEntity ?? null)
  const [busy, setBusy] = useState(false)

  return <section className='space-y-3 border-t pt-4'>
    <h2 className='font-medium'>Business lifecycle and approval configuration</h2>
    <EntityPicker value={entity} onChange={setEntity} disabled={busy} discoveryPath='authorization/lifecycle-targets' />
    {entity && <LifecycleDetails key={entity.id} entity={entity} busy={busy} setBusy={setBusy} />}
  </section>
}

function LifecycleDetails({ entity, busy, setBusy }: { entity: Entity; busy: boolean; setBusy: (value: boolean) => void }) {
  const base = `businesses/${encodeURIComponent(entity.id)}/lifecycle`
  const [revision, setRevision] = useState(0)
  const [page, setPage] = useState(1)
  const [message, setMessage] = useState('')
  const [error, setError] = useState('')
  const submitting = useRef(false)
  const lifecycle = usePage<Lifecycle>(entity.can_execute ? base : null, revision)
  const inbox = usePage<Page<LifecycleRequest>>(`${base}/closure-approvals?page=${page}`, revision)
  const [policyState, setPolicyState] = useState(entity.policy_states?.[0] ?? '')
  const policy = usePage<Policy>(entity.can_configure_closure && policyState ? `${base}/closure-policy?target_state=${encodeURIComponent(policyState)}` : null, revision)

  async function run(path: string, body: unknown, messageFor: (result: { status?: string }) => string) {
    if (submitting.current) return false
    submitting.current = true; setBusy(true); setMessage(''); setError('')

    try { setMessage(messageFor(await api<{ status?: string }>(path, 'POST', body))); setRevision(old => old + 1);

 return true }
    catch (e) { setError(e instanceof Error ? e.message : String(e));

 return false }
    finally { submitting.current = false; setBusy(false) }
  }

  return <div className='space-y-4 rounded border p-3'>
    {lifecycle.loading && <p>Loading business status…</p>}{lifecycle.error && <p role='alert'>{lifecycle.error}</p>}
    {lifecycle.data && <TransitionForm key={lifecycle.data.version} current={lifecycle.data} busy={busy} submit={body => run(base, body, result => result.status === 'pending' ? 'Transition submitted for approval.' : 'Business status updated.')} />}
    {entity.can_configure_closure && <div className='space-y-3'>
      <h3 className='font-medium'>Transition approval policy</h3>
      <p className='text-sm text-muted-foreground'>Transition review and approval policy change review are separate. Policy changes follow the configured Approval Policy Change policy for this business.</p>
      <label className='block text-sm'>Target status<select className='w-full rounded border bg-background p-2' value={policyState} disabled={busy} onChange={event => setPolicyState(event.target.value)}>{entity.policy_states?.map(state => <option key={state}>{state}</option>)}</select></label>
      {policy.loading && <p>Loading configuration…</p>}{policy.error && <p role='alert'>{policy.error}</p>}
      {policy.data && <PolicyForm key={`${policy.data.target_state}:${policy.data.version}`} policy={policy.data} base={base} busy={busy} submit={body => run(`${base}/closure-policy`, body, result => result.status === 'pending' ? 'Policy change submitted for independent approval.' : 'Policy updated.')} />}
    </div>}
    <div className='space-y-2 border-t pt-3'>
      <h3 className='font-medium'>Pending lifecycle requests</h3>
      {inbox.loading && <p>Loading requests…</p>}{inbox.error && <p role='alert'>{inbox.error}</p>}
      {malformedAlert(inbox.data?.data) && <p role='alert'>{MALFORMED_RESPONSE}</p>}
      {toArray<LifecycleRequest>(inbox.data?.data)?.length === 0 && <p>No visible pending requests.</p>}
      {toArray<LifecycleRequest>(inbox.data?.data)?.map(row => <LifecycleRequestRow key={row.id} row={row} busy={busy} base={base} submitRequest={run} />)}
      <Pager page={page} setPage={setPage} data={inbox.data} />
    </div>
    <Button type='button' variant='outline' disabled={busy} onClick={() => setRevision(old => old + 1)}>Refresh lifecycle</Button>
    {error && <p role='alert'>{error}</p>}<p role='status'>{message}</p>
  </div>
}

function TransitionForm({ current, busy, submit }: { current: Lifecycle; busy: boolean; submit: (body: unknown) => Promise<boolean> }) {
  const [state, setState] = useState('')
  const [reason, setReason] = useState('')
  const [confirmed, setConfirmed] = useState(false)
  const retry = useRef<{ payload: string; operation: string } | null>(null)

  return <form className='space-y-2' onSubmit={async event => {
    event.preventDefault()
    if (!state || !reason.trim() || busy) return
    const data = { state, expected_version: current.version, reason: reason.trim(), verification_confirmed: confirmed }
    const payload = JSON.stringify(data)
    const operation = retry.current?.payload === payload ? retry.current.operation : crypto.randomUUID()

    retry.current = { payload, operation }
    if (await submit({ ...data, operation_id: operation })) { retry.current = null; setState(''); setReason(''); setConfirmed(false) }
  }}>
    <h3 className='font-medium'>Current status: {current.state}</h3>
    {current.allowed_transitions.length > 0 && <fieldset disabled={busy} className='space-y-2'>
      <label className='block text-sm'>New status<select required className='w-full rounded border bg-background p-2' value={state} onChange={event => { setState(event.target.value); setConfirmed(false) }}><option value=''>Select status</option>{current.allowed_transitions.map(value => <option key={value}>{value}</option>)}</select></label>
      <label className='block text-sm'>Reason<Input required maxLength={500} value={reason} onChange={event => setReason(event.target.value)} /></label>
      {current.state === 'Pending Verification' && state === 'Active' && <label className='flex gap-2 text-sm'><input required type='checkbox' checked={confirmed} onChange={event => setConfirmed(event.target.checked)} />Business verification is complete.</label>}
      <Button type='submit' disabled={busy || !state}>Submit status change</Button>
    </fieldset>}
  </form>
}

function PolicyForm({ policy, base, busy, submit }: { policy: Policy; base: string; busy: boolean; submit: (body: unknown) => Promise<boolean> }) {
  const [stages, setStages] = useState(() => policy.stages.map(stage => ({ reviewers: stage.reviewers.join(', '), reviewer_roles: stage.reviewer_roles.join(', '), required: stage.required })))

  function updateStage(index: number, patch: Partial<(typeof stages)[number]>) {
    setRisk(false); setStages(old => old.map((stage, i) => i === index ? { ...stage, ...patch } : stage))
  }

  const [expiry, setExpiry] = useState(policy.expiry_minutes?.toString() ?? '')
  const [reason, setReason] = useState('')
  const [cancel, setCancel] = useState(false)
  const [risk, setRisk] = useState(false)

  return <form className='space-y-2' onSubmit={async event => {
    event.preventDefault()
    if (busy || !risk || !reason.trim()) return
    if (await submit({ target_state: policy.target_state, stages: stages.map(stage => ({ reviewers: splitCodes(stage.reviewers), reviewer_roles: stage.reviewer_roles.split(/[\s,]+/).filter(Boolean), required: stage.required })), expiry_minutes: expiry === '' ? null : Number(expiry), expected_version: policy.version, reason: reason.trim(), cancel_pending: cancel, risk_confirmed: risk })) { setRisk(false); setReason('') }
  }}>
    <p className='text-sm'>Version {policy.version}</p>
    <fieldset disabled={busy} className='space-y-2'>
      <p className='text-sm'>Stages execute in order. An empty stage list disables transition approval.</p>
      {stages.map((stage, index) => <div key={index} className='space-y-2 rounded border p-2'>
        <p className='font-medium'>Stage {index + 1}</p>
        <label className='block text-sm'>Reviewer User Codes (comma separated)<Input value={stage.reviewers} onChange={event => updateStage(index, { reviewers: event.target.value })} /></label>
        <label className='block text-sm'>Main Portal reviewer Role IDs (comma separated)<Input value={stage.reviewer_roles} onChange={event => updateStage(index, { reviewer_roles: event.target.value })} /></label>
        <ReviewerCandidatePicker roles disabled={busy} value={stage.reviewer_roles} onChange={value => updateStage(index, { reviewer_roles: value })} searchPath={(search, page) => `${base}/closure-policy/reviewer-roles?search=${encodeURIComponent(search)}&page=${page}`} />
        <label className='block text-sm'>Required independent votes<Input type='number' required min={1} max={10} value={stage.required} onChange={event => updateStage(index, { required: Number(event.target.value) })} /></label>
        <Button type='button' variant='outline' onClick={() => { setRisk(false); setStages(old => old.filter((_, i) => i !== index)) }}>Remove stage</Button>
      </div>)}
      <Button type='button' variant='outline' disabled={stages.length >= 10} onClick={() => { setRisk(false); setStages(old => [...old, { reviewers: '', reviewer_roles: '', required: 1 }]) }}>Add approval stage</Button>
      <label className='block text-sm'>Expiry minutes (optional)<Input type='number' min={1} max={525600} value={expiry} onChange={event => { setExpiry(event.target.value); setRisk(false) }} /></label>
      <label className='block text-sm'>Reason<Input required maxLength={500} value={reason} onChange={event => setReason(event.target.value)} /></label>
      <label className='flex gap-2 text-sm'><input type='checkbox' checked={cancel} onChange={event => { setCancel(event.target.checked); setRisk(false) }} />Cancel pending transitions for this target status</label>
      <p role='alert' className='text-sm'>Reducing approval protection or cancelling pending transitions can affect business security. Review the proposal before confirming.</p>
      <label className='flex gap-2 text-sm'><input type='checkbox' required checked={risk} onChange={event => setRisk(event.target.checked)} />I confirm the security impact.</label>
      <Button type='submit' disabled={busy || !risk}>Submit policy change</Button>
    </fieldset>
  </form>
}
