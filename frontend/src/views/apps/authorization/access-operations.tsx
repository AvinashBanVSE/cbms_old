'use client'

import { useRef, useState } from 'react'

import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { api, EntityPicker, Pager, usePage, toArray } from './client'
import type { Entity, Page } from './client'
import { accessPolicyOperations } from './catalogue-contract'
import { approvalResult } from './approval-contract'
import { accessActionTargetPath, accessActionUsersPath, accessActionPermissionsPath, credentialPolicyPath, credentialReissuePath, permissionNames, accessDecisionPath, accessPaths, accessSubmissionResult, delegationListPath, delegationRevocationPath } from './access-operation-contract'
import type { AccessBinding, AccessPolicyOperation, AccessRequest, AccessResponse, AccountState, DirectAccess, RevocableDelegation, AccessPermissionCatalogue, CredentialPolicy } from './access-operation-contract'

// Runtime guard: the delegation list is an authoritative array contract; a malformed payload must
// render a controlled empty state rather than crash the delegation panel.
// toArray() (SSOT client) returns null for a non-array, so a malformed success payload surfaces a
// controlled error instead of a misleading empty-success state.
const MALFORMED_RESPONSE = 'Malformed response received. The request list could not be read; refresh before retrying. No decisions have been made.'

function malformedAlert(value: unknown) {
  return value !== undefined && !Array.isArray(value)
}

export function AccessOperations({ initialEntity }: { initialEntity?: Entity }) {
  const [operation, setOperation] = useState<AccessPolicyOperation>('account_provision')
  const [code, setCode] = useState('')
  const [selected, setSelected] = useState<Entity | null>(initialEntity ?? null)
  const [binding, setBinding] = useState<AccessBinding | null>(null)
  const [busy, setBusy] = useState(false)
  const requiresUser = operation === 'direct_access' || operation === 'account_restore'

  function choose(entity: Entity | null) {
    setSelected(entity); setBinding(null); setCode('')
  }

  function load() {
    if (busy || !selected || (requiresUser && !code)) return
    const business = selected.id
    const tenant = selected.tenant_id

    if (operation === 'account_provision') {
      if (selected.kind === 'Sub-Portal') setBinding({ operation, business, tenant: null })
      else if (tenant) setBinding({ operation, business, tenant })

      return
    }

    if (operation === 'account_restore' && selected.kind === 'Sub-Portal') {
      setBinding({ operation, tenant: null, business, code });

 return
    }

    if (!tenant) return

    switch (operation) {
      case 'account_restore': setBinding({ operation, tenant, code }); break
      case 'direct_access': setBinding({ operation, tenant, business, code }); break
      case 'delegate_access': setBinding({ operation, tenant, business }); break
    }
  }

  return <section className='space-y-3 border-t pt-4'>
    <h2 className='font-medium'>Access operation requests</h2>
    <p className='text-sm text-muted-foreground'>Select an authorized target to submit or review requests. Execution and review are independent permissions. The server determines the applicable policy and eligible reviewers.</p>
    <form className='space-y-2' onSubmit={event => { event.preventDefault(); load() }}>
      <fieldset disabled={busy} className='space-y-2'>
        <label className='block text-sm'>Operation<select className='w-full rounded border bg-background p-2' value={operation} onChange={event => { setOperation(event.target.value as AccessPolicyOperation); choose(null) }}>{Object.entries(accessPolicyOperations).map(([key, label]) => <option key={key} value={key}>{label}</option>)}</select></label>
        <EntityPicker key={operation} value={selected} onChange={choose} disabled={busy} discoveryPath={accessActionTargetPath(operation)} />
        {selected && requiresUser && <UserCodePicker key={`${operation}:${selected.id}`} operation={operation} business={selected.id} value={code} onChange={value => { setCode(value); setBinding(null) }} disabled={busy} />}
        <Button type='submit' disabled={!selected || (requiresUser && !code)}>Load operation</Button>
      </fieldset>
    </form>
    {binding && <BoundOperation key={accessPaths(binding).inbox} binding={binding} canExecute={selected?.can_execute !== false} busy={busy} setBusy={setBusy} />}
  </section>
}

function UserCodePicker({ operation, business, value, onChange, disabled }: { operation: AccessPolicyOperation; business: string; value: string; onChange: (code: string) => void; disabled: boolean }) {
  const [search, setSearch] = useState('')
  const [page, setPage] = useState(1)
  const { data, error, loading } = usePage<Page<{ code: string }>>(`${accessActionUsersPath(operation, business)}?search=${encodeURIComponent(search)}&page=${page}`)
  const users = [...new Map((data?.data ?? []).map(user => [user.code, user])).values()]

  return <div className='space-y-2'>
    <label className='block text-sm'>Search user code<Input value={search} maxLength={6} disabled={disabled} onChange={event => { setSearch(event.target.value.toUpperCase().replace(/[^A-Z0-9]/g, '')); setPage(1) }} /></label>
    {error && <p role='alert'>{error}</p>}{loading && <p>Loading users…</p>}
    <select aria-label='Choose user code' className='w-full rounded border bg-background p-2' disabled={disabled || loading} value={users.some(user => user.code === value) ? value : ''} onChange={event => onChange(event.target.value)}><option key='empty' value=''>Choose user</option>{users.map(user => <option key={user.code}>{user.code}</option>)}</select>
    <Pager page={page} setPage={setPage} data={data} />
  </div>
}

function BoundOperation({ binding, canExecute, busy, setBusy }: { binding: AccessBinding; canExecute: boolean; busy: boolean; setBusy: (value: boolean) => void }) {
  const [revision, setRevision] = useState(0)
  const [message, setMessage] = useState('')
  const [failure, setFailure] = useState('')
  const [reissueBusy, setReissueBusy] = useState(false)
  const submitting = useRef(false)
  const paths = accessPaths(binding)
  const current = usePage<DirectAccess | AccountState>(canExecute ? paths.current : null, revision)
  const queue = usePage<AccessRequest[]>(paths.inbox, revision)
  const permissionCatalogue = usePage<AccessPermissionCatalogue>(accessActionPermissionsPath(binding), revision)
  const credentialPolicy = usePage<CredentialPolicy>(binding.operation === 'account_provision' && binding.tenant ? credentialPolicyPath(binding.tenant) : null, revision)
  const labels = permissionCatalogue.data?.labels ?? {}
  const refresh = () => setRevision(value => value + 1)
  const policyMissing = binding.operation === 'account_provision' && binding.tenant !== null && credentialPolicy.data?.mode === null
  const policyLoading = binding.operation === 'account_provision' && binding.tenant !== null && credentialPolicy.loading
  const policyError = binding.operation === 'account_provision' && binding.tenant !== null ? credentialPolicy.error : undefined

  async function reissue(code: string) {
    if (!binding.tenant || reissueBusy || submitting.current) return
    setReissueBusy(true); setMessage(''); setFailure('')

    try {
      const result = await api<{ delivery?: string }>(credentialReissuePath(binding.tenant), 'POST', { code })

      setMessage(result.delivery === 'sent' ? 'Credential reissue sent by Email.' : 'Credential reissue was not delivered. Use the approved recovery path.')
    } catch (error) { setFailure(error instanceof Error ? error.message : String(error)) }
    finally { setReissueBusy(false) }
  }

  async function run(path: string, body: unknown, decision = false) {
    if (submitting.current) return
    submitting.current = true
    setBusy(true); setMessage(''); setFailure('')

    try {
      const result = await api<AccessResponse>(path, 'POST', body)

      setMessage(decision ? approvalResult(result.status ?? 'unknown') : accessSubmissionResult(result))
    } catch (error) { setFailure(error instanceof Error ? error.message : String(error)) }
    finally { refresh(); submitting.current = false; setBusy(false) }
  }

  return <div className='space-y-3 rounded border p-3'>
    <h3 className='font-medium'>{accessPolicyOperations[binding.operation]}</h3>
    <Button variant='outline' disabled={busy} onClick={refresh}>Refresh target and requests</Button>
    {current.loading && <p>Loading current state…</p>}{current.error && <p role='alert'>{current.error}</p>}
    {permissionCatalogue.loading && <p>Loading permissions…</p>}{permissionCatalogue.error && <p role='alert'>{permissionCatalogue.error}</p>}
    {policyLoading && <p>Loading credential setup policy…</p>}{policyError && <p role='alert'>{policyError}</p>}
    {policyMissing && <p role='alert'>Configure an applicable credential setup policy before provisioning an Organization user.</p>}
    {canExecute && !policyMissing && !policyLoading && (!paths.current || current.data) && (binding.operation === 'account_restore' || (permissionCatalogue.data && permissionCatalogue.data.can_execute !== false)) && <OperationForm key={`operation:${revision}`} binding={binding} current={current.data} catalogue={permissionCatalogue.data} busy={busy} onSubmit={body => void run(paths.submit, body)} onReissue={binding.operation === 'account_provision' && binding.tenant !== null ? code => void reissue(code) : undefined} />}
    {canExecute && binding.operation === 'delegate_access' && <DelegationRevocations key={`delegations:${revision}`} binding={binding} labels={labels} busy={busy} onRevoke={(id, reason) => void run(delegationRevocationPath(id), { reason })} />}
    {!canExecute && <p className='text-sm text-muted-foreground'>Review only. Operation execution is not available under your current authority.</p>}
    <h4 className='font-medium'>Pending operation requests</h4>
    {queue.loading && <p>Loading requests…</p>}{queue.error && <p role='alert'>{queue.error}</p>}
    {malformedAlert(queue.data) && <p role='alert'>{MALFORMED_RESPONSE}</p>}
    {toArray<AccessRequest>(queue.data)?.length === 0 && <p>No pending requests.</p>}
    {toArray<AccessRequest>(queue.data)?.map(row => <div key={row.id} className='space-y-2 rounded border p-3'>
      <dl className='grid gap-1 break-all text-sm'>
        <div><dt>Request ID</dt><dd>{row.id}</dd></div><div><dt>Requester ID</dt><dd>{row.requester_id}</dd></div>
        <div><dt>Approval stage</dt><dd>{row.stage + 1}</dd></div><div><dt>Reason</dt><dd>{row.payload.reason}</dd></div>
        {row.payload.code && <div><dt>User code</dt><dd>{row.payload.code}</dd></div>}
        {row.payload.plan && <><div><dt>Account email</dt><dd>{row.payload.plan.email}</dd></div><div><dt>Requested permissions</dt><dd>{permissionNames(row.payload.plan.actions, labels)}</dd></div><div><dt>Setup mode</dt><dd>{row.payload.plan.mode}</dd></div></>}
        {row.payload.expected_state && <div><dt>Account transition</dt><dd>{row.payload.expected_state} → {row.payload.state}</dd></div>}
        {row.payload.before && <AccessDetails title='Previous access' value={row.payload.before} labels={labels} />}
        {row.payload.after && <AccessDetails title='Requested access' value={row.payload.after} labels={labels} />}
        {row.expires_at && <div><dt>Request expiry</dt><dd>{row.expires_at}</dd></div>}
      </dl>
      <div className='flex gap-2'>{(['approve', 'reject'] as const).map(decision => <Button key={decision} variant={decision === 'reject' ? 'destructive' : 'default'} disabled={busy || row.can_decide !== true || row.status !== 'pending'} onClick={() => { if (row.can_decide === true && row.status === 'pending') void run(accessDecisionPath(binding, row.id), { decision }, true) }}>{decision === 'approve' ? 'Approve' : 'Reject'}</Button>)}</div>
      {!row.can_decide && <p className='text-sm text-muted-foreground'>Read only. You are not an eligible reviewer for this stage.</p>}
    </div>)}
    {failure && <p role='alert'>{failure}</p>}<p role='status'>{message}</p>
  </div>
}

function DelegationRevocations({ binding, labels, busy, onRevoke }: { labels: Record<string, string>; binding: Extract<AccessBinding, { operation: 'delegate_access' }>; busy: boolean; onRevoke: (id: string, reason: string) => void }) {
  const [page, setPage] = useState(1)
  const [selected, setSelected] = useState<string | null>(null)
  const [reason, setReason] = useState('')
  const grants = usePage<Page<RevocableDelegation>>(delegationListPath(binding, page))

  return <section className='space-y-2 border-t pt-3'>
    <h4 className='font-medium'>Unexpired delegations</h4>
    <p className='text-sm text-muted-foreground'>Includes currently unusable delegations. A listed grant is not proof of effective access.</p>
    {grants.loading && <p>Loading delegations…</p>}{grants.error && <p role='alert'>{grants.error}</p>}
    {malformedAlert(grants.data?.data) && <p role='alert'>{MALFORMED_RESPONSE}</p>}
    {toArray<RevocableDelegation>(grants.data?.data)?.length === 0 && <p>No unexpired, unrevoked delegations on this page.</p>}
    {toArray<RevocableDelegation>(grants.data?.data)?.map(grant => <div key={grant.id} className='space-y-2 rounded border p-3 text-sm'>
      <p>Recipient: {grant.code}</p><p>Permissions: {permissionNames(grant.allowed_actions, labels)}</p>
      <p>Starts: {grant.starts_at}</p><p>Expires: {grant.ends_at}</p>
      {grant.inactive_actions.length > 0 && <p className='text-muted-foreground'>Revocation is frozen while these permissions are inactive: {permissionNames(grant.inactive_actions, labels)}.</p>}
      <Button type='button' variant='outline' disabled={busy || grant.inactive_actions.length > 0} onClick={() => { setSelected(grant.id); setReason('') }}>Select for revocation</Button>
      {selected === grant.id && grant.inactive_actions.length === 0 && <form className='space-y-2' onSubmit={event => { event.preventDefault(); if (!busy && reason.trim()) onRevoke(grant.id, reason.trim()) }}>
        <label className='block'>Revocation reason<Input required maxLength={500} disabled={busy} value={reason} onChange={event => setReason(event.target.value)} /></label>
        <Button type='submit' variant='destructive' disabled={busy || !reason.trim()}>Revoke delegation</Button>
        <Button type='button' variant='outline' disabled={busy} onClick={() => { setSelected(null); setReason('') }}>Cancel</Button>
      </form>}
    </div>)}
    <fieldset disabled={busy}><Pager page={page} setPage={value => { setPage(value); setSelected(null); setReason('') }} data={grants.data} /></fieldset>
  </section>
}

function AccessDetails({ title, value, labels }: { labels: Record<string, string>; title: string; value: DirectAccess | { actions: string[]; minutes: number } }) {
  return <div><dt>{title}</dt><dd>Permissions: {permissionNames(value.actions, labels)}</dd>{'associated' in value && <dd>Association: {value.associated ? 'Yes' : 'No'}; in scope: {value.in_scope ? 'Yes' : 'No'}</dd>}{'minutes' in value && <dd>Duration: {value.minutes} minutes</dd>}</div>
}

function OperationForm({ binding, current, catalogue, busy, onSubmit, onReissue }: { catalogue?: AccessPermissionCatalogue; binding: AccessBinding; current?: DirectAccess | AccountState; busy: boolean; onSubmit: (body: unknown) => void; onReissue?: (code: string) => void }) {
  const direct = current && 'associated' in current ? current : undefined
  const lifecycle = current && 'state' in current ? current : undefined
  const [associated, setAssociated] = useState(direct?.associated ?? false)
  const [inScope, setInScope] = useState(direct?.in_scope ?? false)
  const [permissionCodes, setPermissionCodes] = useState<string[]>(direct?.actions ?? [])
  const [email, setEmail] = useState('')
  const [recipient, setRecipient] = useState('')
  const [minutes, setMinutes] = useState('')
  const [state, setState] = useState('')
  const [reason, setReason] = useState('')
  const [reissueCode, setReissueCode] = useState('')
  const provider = binding.operation === 'account_provision' && binding.tenant === null
  const permissionChoices = [...new Set([...(catalogue?.data ?? []), ...(direct?.actions ?? [])])].sort((a, b) => (catalogue?.labels[a] ?? '').localeCompare(catalogue?.labels[b] ?? ''))
  const requiresPermission = binding.operation === 'account_provision' || binding.operation === 'delegate_access'
  const restriction = direct !== undefined && ((direct.associated && !associated) || (direct.in_scope && !inScope) || direct.actions.some(action => !permissionCodes.includes(action)))
  const reasonRequired = restriction || binding.operation === 'account_restore' || binding.operation === 'delegate_access' || (direct !== undefined && catalogue?.scope_editable === false && permissionCodes.some(action => !direct.actions.includes(action)))

  function submit() {
    if (busy || (reasonRequired && !reason.trim()) || (requiresPermission && permissionCodes.length === 0)) return
    const common = { ...(reason.trim() ? { reason: reason.trim() } : {}) }

    switch (binding.operation) {
      case 'account_provision': onSubmit(provider ? { ...common, email, permission: permissionCodes[0] } : { ...common, email, business_id: binding.business, actions: permissionCodes }); break
      case 'direct_access': if (direct) onSubmit({ ...common, associated, in_scope: inScope, actions: permissionCodes }); break
      case 'delegate_access': onSubmit({ ...common, code: recipient, minutes: Number(minutes), actions: permissionCodes }); break
      case 'account_restore': if (lifecycle?.allowed_transitions.includes(state)) onSubmit({ ...common, state, expected_state: lifecycle.state }); break
    }
  }

  function reissue() {
    if (busy || !onReissue || !/^[A-Z]{2}[0-9]{4}$/.test(reissueCode)) return
    onReissue(reissueCode)
  }

  return <><form className='space-y-3' onSubmit={event => { event.preventDefault(); submit() }}>
    <fieldset disabled={busy} className='space-y-2'>
      {binding.operation === 'account_provision' && <label className='block text-sm'>Account email<Input type='email' required maxLength={254} value={email} onChange={event => setEmail(event.target.value)} /></label>}
      {binding.operation === 'delegate_access' && <><UserCodePicker operation={binding.operation} business={binding.business} value={recipient} onChange={value => { setRecipient(value) }} disabled={busy} /><label className='block text-sm'>Recipient user code<Input required pattern='[A-Z]{2}[0-9]{4}' maxLength={6} value={recipient} onChange={event => { setRecipient(event.target.value.toUpperCase()) }} /></label><label className='block text-sm'>Duration (minutes)<Input type='number' required min={1} max={43200} value={minutes} onChange={event => setMinutes(event.target.value)} /></label></>}
      {direct && <><dl className='text-sm'><AccessDetails title='Current access' value={direct} labels={catalogue?.labels ?? {}} /></dl><label className='flex gap-2 text-sm'><input type='checkbox' disabled={catalogue?.scope_editable !== true} checked={associated} onChange={event => setAssociated(event.target.checked)} />Associated</label><label className='flex gap-2 text-sm'><input type='checkbox' disabled={catalogue?.scope_editable !== true} checked={inScope} onChange={event => setInScope(event.target.checked)} />In scope</label></>}
      {binding.operation !== 'account_restore' && <div className='space-y-2'>
        <p className='text-sm font-medium'>Permissions</p>
        {permissionChoices.length === 0 && <p className='text-sm text-muted-foreground'>No eligible permissions are available.</p>}
        {permissionChoices.map(action => <label key={action} className='flex gap-2 text-sm'>
          <input type={provider ? 'radio' : 'checkbox'} name={provider ? 'provider-permission' : undefined} checked={permissionCodes.includes(action)} disabled={catalogue?.inactive.includes(action) || (permissionCodes.includes(action) ? catalogue?.removable !== undefined && !catalogue.removable.includes(action) : !catalogue?.data.includes(action))} onChange={event => setPermissionCodes(previous => provider ? [action] : event.target.checked ? [...previous, action] : previous.filter(value => value !== action))} />
          {catalogue?.labels[action] ?? 'Unavailable permission'}{catalogue?.inactive.includes(action) && <span className='text-muted-foreground'>(Inactive · retained)</span>}
        </label>)}
      </div>}
      {lifecycle && <><p>Current state: {lifecycle.state}</p><label className='block text-sm'>Target state<select required className='w-full rounded border bg-background p-2' value={state} onChange={event => setState(event.target.value)}><option key='empty-state' value=''>Select state</option>{lifecycle.allowed_transitions.map(value => <option key={value}>{value}</option>)}</select></label></>}
      <label className='block text-sm'>Reason (required for restrictions and governed changes)<Input required={reasonRequired} maxLength={500} value={reason} onChange={event => setReason(event.target.value)} /></label>
      <Button type='submit' disabled={(binding.operation === 'account_restore' && !state) || (requiresPermission && permissionCodes.length === 0)}>Submit operation</Button>
    </fieldset>
  </form>
  {binding.operation === 'account_provision' && binding.tenant !== null && <form className='space-y-2 rounded border p-3' onSubmit={event => { event.preventDefault(); reissue() }}><p className='text-sm'>If setup delivery failed, reissue credentials to an existing Pending Verification user. This sends the Temporary Password by Email only and never creates another account.</p><Input required pattern='[A-Z]{2}[0-9]{4}' maxLength={6} placeholder='User code' value={reissueCode} onChange={event => setReissueCode(event.target.value.toUpperCase())} /><Button type='submit' variant='outline' disabled={busy || !onReissue || !/^[A-Z]{2}[0-9]{4}$/.test(reissueCode)}>Reissue setup credentials</Button></form>}
  </>
}
