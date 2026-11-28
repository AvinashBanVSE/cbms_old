'use client'

import { useRef, useState } from 'react'

import { Card, CardHeader, CardTitle, CardContent } from '@/components/ui/card'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { api, EntityPicker, ReviewerCandidatePicker, toArray, usePage } from './client'
import type { Entity, Page } from './client'
import { cataloguePath, catalogueApprovalsPath, catalogueEditPath, catalogueDecisionPath, catalogueProposal, catalogueReasonRequired, catalogueSubmissionResult, cataloguePolicyPath, policyApprovalsPath, policyDecisionPath, policyEditorOperations, accessPolicyTargetsPath, accessPolicyPath, cataloguePolicyProposal, policyCancellationFields, cataloguePolicySubmissionResult, catalogueReviewersPath, reviewerIds, accessSourcesPath, sourceBinding, accessSubjectsPath, accessReviewersPath, policyReviewerRolesPath } from './catalogue-contract'
import type { Permission, CatalogueRequest, CatalogueResponse, CataloguePolicy, CataloguePolicyRequest, CataloguePolicyProposal, PolicyEditorOperation, PolicySource, PolicySourceKind, PolicySubject } from './catalogue-contract'
import { typedApprovalOperations, configurationRequestsPath, configurationTargetsPath, recoverySubmissionPath, recoverySubmissionResult } from './catalogue-contract'
import type { TypedApprovalOperation } from './catalogue-contract'
import { approvalResult } from './approval-contract'
import { AccessOperations } from './access-operations'
import { NotificationSettings } from './notification-settings'
import { ModuleAvailabilitySettings } from './module-availability'
import { BusinessLifecycleSettings } from './business-lifecycle'

// A malformed (non-array) payload must surface a controlled error, never a misleading empty-success.
const MALFORMED_RESPONSE = 'Malformed response received. The request list could not be read; refresh before retrying. No decisions have been made.'


// toArray() returns null for a non-array, so `malformed` is a documented controlled-error state.
function malformedAlert(value: unknown) {
  return value !== undefined && !Array.isArray(value)
}

export function LivePermissionsApp() {
  const [revision, setRevision] = useState(0)
  const { data, error, loading } = usePage<{ data: Permission[] }>(cataloguePath, revision)
  const queue = usePage<CatalogueRequest[]>(catalogueApprovalsPath, revision)
  const [search, setSearch] = useState('')
  const [selected, setSelected] = useState<Permission | null>(null)
  const [busy, setBusy] = useState(false)
  const [message, setMessage] = useState('')
  const [failure, setFailure] = useState('')
  const submitting = useRef(false)
  const refresh = () => { setSelected(null); setRevision(value => value + 1) }

  async function run(action: () => Promise<string>) {
    if (submitting.current) return
    submitting.current = true
    setBusy(true)
    setMessage('')
    setFailure('')

    try { setMessage(await action()) }
    catch (e) { setFailure(e instanceof Error ? e.message : String(e)) }
    finally { refresh(); submitting.current = false; setBusy(false) }
  }

  const rows = data?.data.filter(row => row.name.toLowerCase().includes(search.toLowerCase())) ?? []

  return <Card>
    <CardHeader><CardTitle>Permission catalogue</CardTitle></CardHeader>
    <CardContent className='space-y-4'>
      <div className='flex gap-2'><Input placeholder='Search permissions' value={search} onChange={e => setSearch(e.target.value)} /><Button variant='outline' disabled={busy} onClick={refresh}>Refresh</Button></div>
      {error && <p role='alert'>Catalogue management is unavailable: {error}</p>}{loading && <p>Loading…</p>}
      <div className='overflow-x-auto'><table className='w-full text-left text-sm'><thead><tr><th>Permission</th><th>Applicable entities</th><th>Active</th><th>Assignable</th><th>Version</th><th>Actions</th></tr></thead><tbody>{rows.map(row => <tr className='border-t' key={row.id}><td className='p-2'>{row.name}</td><td>{row.contexts.map(c => c.entity_kind).join(', ')}</td><td>{row.active ? 'Yes' : 'No'}</td><td>{row.assignable ? 'Yes' : 'No'}</td><td>{row.version}</td><td><Button size='sm' variant='outline' disabled={busy} onClick={() => setSelected(row)}>Edit</Button></td></tr>)}</tbody></table></div>
      {selected && <Editor key={`${selected.id}:${selected.version}`} row={selected} busy={busy} onCancel={() => setSelected(null)} onSave={(name, active, assignable, reason) => void run(async () => catalogueSubmissionResult(await api<CatalogueResponse>(catalogueEditPath(selected.code), 'PUT', catalogueProposal(selected, name, active, assignable, reason))))} />}
      <section className='space-y-3 border-t pt-4'>
        <h2 className='font-medium'>Catalogue approval requests</h2>
        <p className='text-sm text-muted-foreground'>Review permission is separate from catalogue management. Eligible pending requests can be reviewed without permission to edit the catalogue.</p>
        {queue.loading && <p>Loading requests…</p>}{queue.error && <p role='alert'>{queue.error}</p>}
        {malformedAlert(queue.data) && <p role='alert'>{MALFORMED_RESPONSE}</p>}
        {toArray<CatalogueRequest>(queue.data)?.length === 0 && <p>No pending requests.</p>}
        {toArray<CatalogueRequest>(queue.data)?.map(row => <div key={row.id} className='space-y-2 rounded border p-3'>
          <h3 className='font-medium'>{row.payload.name}</h3>
          <dl className='grid gap-1 break-all text-sm'>
            <div><dt>Proposed name</dt><dd>{row.payload.name}</dd></div>
            <div><dt>Proposed active</dt><dd>{row.payload.active ? 'Yes' : 'No'}</dd></div>
            <div><dt>Proposed assignable</dt><dd>{row.payload.assignable ? 'Yes' : 'No'}</dd></div>
            <div><dt>Expected version</dt><dd>{row.payload.expected_version}</dd></div>
            <div><dt>Reason</dt><dd>{row.payload.reason}</dd></div>
            <div><dt>Requester ID</dt><dd>{row.requester_id}</dd></div>
            <div><dt>Approval stage</dt><dd>{row.stage + 1}</dd></div>
            {row.expires_at && <div><dt>Request expiry</dt><dd>{row.expires_at}</dd></div>}
          </dl>
          <DecisionButtons busy={busy} eligible={row.can_decide} onDecision={decision => void run(async () => approvalResult((await api<{ status: string }>(catalogueDecisionPath(row.id), 'POST', { decision })).status))} />
        </div>)}
      </section>
      <PolicySection path={cataloguePolicyPath} title='Catalogue expansion approval policy' catalogue={true} revision={revision} busy={busy} run={run} />
      <AccessPolicySection revision={revision} busy={busy} run={run} />
      <AccessOperations />
      <ConfigurationApprovalSection />
      <NotificationSettings />
      <ModuleAvailabilitySettings />
      <BusinessLifecycleSettings />
      {failure && <p role='alert'>{failure}</p>}
      <p role='status'>{message}</p>
    </CardContent>
  </Card>
}

type PolicySectionProps = { revision: number; busy: boolean; run: (action: () => Promise<string>) => Promise<void> }

export function LocalApprovalPolicies() {
  const [revision, setRevision] = useState(0)
  const [busy, setBusy] = useState(false)
  const [message, setMessage] = useState('')
  const submitting = useRef(false)

  async function run(action: () => Promise<string>) {
    if (submitting.current) return
    submitting.current = true
    setBusy(true)

    try { setMessage(await action()) }
    catch (error) { setMessage(error instanceof Error ? error.message : String(error)) }
    finally { submitting.current = false; setBusy(false); setRevision(value => value + 1) }
  }

  return <Card><CardContent className='space-y-4'><AccessPolicySection revision={revision} busy={busy} run={run} /><ConfigurationApprovalSection /><BusinessLifecycleSettings /><p role='status'>{message}</p></CardContent></Card>
}

type ConfigurationRequest = { id: string; stage: number; expires_at: string | null; can_decide: boolean; summary: Record<string, string | number | string[]> }

function ConfigurationApprovalSection() {
  const [operation, setOperation] = useState<TypedApprovalOperation>('notification_configuration_change')
  const [entity, setEntity] = useState<Entity | null>(null)
  const [revision, setRevision] = useState(0)
  const [busy, setBusy] = useState(false)
  const [message, setMessage] = useState('')
  const [code, setCode] = useState('')
  const [reason, setReason] = useState('')
  const [replace, setReplace] = useState(false)
  const submitting = useRef(false)
  const path = entity ? configurationRequestsPath(entity.id, operation) : null
  const queue = usePage<ConfigurationRequest[]>(path, revision)
  const recoveryPath = operation === 'account_recovery' && entity?.can_execute ? recoverySubmissionPath(entity) : null

  async function recover() {
    if (!recoveryPath || submitting.current) return
    submitting.current = true; setBusy(true); setMessage('')

    try {
      setMessage(recoverySubmissionResult(await api<{status?: string; delivery?: string}>(recoveryPath, 'POST', {code, reason: reason.trim(), replace_authenticator: replace})))
      setCode(''); setReason(''); setReplace(false)
    } catch (error) { setMessage(error instanceof Error ? error.message : String(error)) }
    finally { submitting.current = false; setBusy(false); setRevision(v => v + 1) }
  }

  async function decide(id: string, decision: 'approve' | 'reject') {
    if (!path || submitting.current) return
    submitting.current = true; setBusy(true); setMessage('')

    try { const result = await api<{ status: string; delivery?: string }>(`${path}/${encodeURIComponent(id)}/decision`, 'POST', { decision });

 setMessage(result.delivery ? recoverySubmissionResult(result) : approvalResult(result.status)) }
    catch (error) { setMessage(error instanceof Error ? error.message : String(error)) }
    finally { submitting.current = false; setBusy(false); setRevision(v => v + 1) }
  }

  return <section className='space-y-3 border-t pt-4'>
    <h2 className='font-medium'>Operation approval requests</h2>
    <label className='block text-sm'>Operation<select className='block w-full rounded border bg-background p-2' disabled={busy} value={operation} onChange={e => { setOperation(e.target.value as TypedApprovalOperation); setEntity(null); setCode(''); setReason(''); setReplace(false); setMessage('') }}>
      {Object.entries(typedApprovalOperations).map(([key, label]) => <option key={key} value={key}>{label}</option>)}
    </select></label>
    <EntityPicker key={operation} value={entity} onChange={value => { setEntity(value); setCode(''); setReason(''); setReplace(false) }} disabled={busy} discoveryPath={configurationTargetsPath(operation)} />
    {recoveryPath && <form className='space-y-2 rounded border p-3' onSubmit={event => { event.preventDefault(); void recover() }}>
      <h3 className='font-medium'>Initiate account recovery</h3>
      <label className='block text-sm'>User code<Input required pattern='[A-Z]{2}[0-9]{4}' maxLength={6} value={code} disabled={busy} onChange={e => setCode(e.target.value.toUpperCase())} /></label>
      <label className='block text-sm'>Reason<Input required maxLength={500} value={reason} disabled={busy} onChange={e => setReason(e.target.value)} /></label>
      <label className='flex gap-2 text-sm'><input type='checkbox' checked={replace} disabled={busy} onChange={e => setReplace(e.target.checked)} />Replace authenticator (requires appropriate authority)</label>
      <p className='text-sm'>Recovery invalidates current credentials and sessions when executed. Locked, suspended or deactivated accounts remain restricted until separately restored. Configured approval applies.</p>
      <Button type='submit' disabled={busy || !reason.trim() || !/^[A-Z]{2}[0-9]{4}$/.test(code)}>Request recovery</Button>
    </form>}
    {path && <Button type='button' variant='outline' disabled={busy} onClick={() => setRevision(v => v + 1)}>Refresh requests</Button>}
    {queue.error && <p role='alert'>{queue.error}</p>}{queue.loading && <p>Loading requests…</p>}
    {malformedAlert(queue.data) && <p role='alert'>{MALFORMED_RESPONSE}</p>}
    {toArray<ConfigurationRequest>(queue.data)?.length === 0 && <p>No pending requests.</p>}
    {toArray<ConfigurationRequest>(queue.data)?.map(row => <div className='space-y-2 rounded border p-3' key={row.id}>
      <dl className='space-y-1 text-sm'>{Object.entries(row.summary).map(([label, value]) => <div key={label}><dt className='font-medium'>{label}</dt><dd>{Array.isArray(value) ? value.join(', ') || 'None' : value}</dd></div>)}</dl>
      <p className='text-sm'>Approval stage {row.stage + 1}{row.expires_at ? ` · Expires ${row.expires_at}` : ''}</p>
      <DecisionButtons busy={busy} eligible={row.can_decide} onDecision={decision => void decide(row.id, decision)} />
    </div>)}
    <p role='status'>{message}</p>
  </section>
}

function AccessPolicySection({ revision, busy, run }: PolicySectionProps) {
  const [businessInput, setBusinessInput] = useState<Entity | null>(null)
  const [operation, setOperation] = useState<PolicyEditorOperation>('account_provision')
  const [binding, setBinding] = useState<{ business: string; operation: PolicyEditorOperation } | null>(null)
  const path = binding ? accessPolicyPath(binding.business, binding.operation) : null
  const capabilities = usePage<CataloguePolicy>(path, revision)

  return <section className='space-y-3 border-t pt-4'>
    <h2 className='font-medium'>Operation and configuration approval policies</h2>
    <form className='space-y-2' onSubmit={event => { event.preventDefault(); if (!busy && businessInput) setBinding({ business: businessInput.id, operation }) }}>
      <label className='block text-sm'>Operation<select className='w-full rounded-md border bg-background p-2' value={operation} disabled={busy} onChange={event => { setOperation(event.target.value as PolicyEditorOperation); setBusinessInput(null); setBinding(null) }}>
        {Object.entries(policyEditorOperations).map(([key, label]) => <option key={key} value={key}>{label}</option>)}
      </select></label>
      <EntityPicker key={operation} discoveryPath={accessPolicyTargetsPath(operation)} value={businessInput} disabled={busy} onChange={entity => { setBusinessInput(entity); setBinding(null) }} />
      <Button type='submit' disabled={busy || businessInput === null}>Load operation policy</Button>
    </form>
    {binding && path && <PolicySection key={path} path={path} title={`${policyEditorOperations[binding.operation]} · ${binding.business}`} catalogue={false} revision={revision} busy={busy} run={run} />}
    {binding && path && capabilities.data && <AccessSources key={path} path={path} governingEditable={capabilities.data.governing_editable === true} revision={revision} busy={busy} run={run} />}
  </section>
}

function AccessSources({ path, governingEditable, revision, busy, run }: PolicySectionProps & { path: string; governingEditable: boolean }) {
  const sources = usePage<PolicySource[]>(accessSourcesPath(path), revision)
  const [selection, setSelection] = useState<string | null>(null)
  const [kind, setKind] = useState<PolicySourceKind>('user')
  const [subject, setSubject] = useState<PolicySubject | null>(null)
  const current = sources.data?.find(row => row.id === selection)
  const creating = selection === 'new'
  const binding = current ? sourceBinding(current.source, current.user_id ?? current.role_id ?? '', current.id) : sourceBinding(kind, subject?.id ?? '')
  const validSubject = current || !['user', 'role'].includes(kind) || subject !== null

  return <section className='space-y-3 rounded border p-3'>
    <h3 className='font-medium'>Governing and subject policy sources</h3>
    {sources.loading && <p>Loading sources…</p>}{sources.error && <p role='alert'>{sources.error}</p>}
    {malformedAlert(sources.data) && <p role='alert'>{MALFORMED_RESPONSE}</p>}
    {!malformedAlert(sources.data) && sources.data && <><Button type='button' variant='outline' disabled={busy} onClick={() => { setSelection('new'); setKind(governingEditable ? 'inherited' : 'user'); setSubject(null) }}>Create source</Button>
      {(toArray<PolicySource>(sources.data) ?? []).map(row => <div className='flex flex-wrap items-center gap-2 break-all rounded border p-2 text-sm' key={row.id}>
        <span>{row.source} · Version {row.version} · {row.user_id ?? row.role_id ?? row.governing_business_id}{row.source === 'user' && row.explicit_no_approval && row.stages.length === 0 ? ' · Explicit no-approval policy' : ''}</span>
        <Button type='button' variant='outline' size='sm' disabled={busy} onClick={() => setSelection(row.id)}>Edit</Button>
      </div>)}</>}
    {creating && <div className='space-y-2'>
      <label className='block text-sm'>Source type<select className='w-full rounded-md border bg-background p-2' value={kind} disabled={busy} onChange={event => { setKind(event.target.value as PolicySourceKind); setSubject(null) }}>
        {(governingEditable ? ['inherited', 'user', 'role'] : ['user', 'role']).map(value => <option key={value}>{value}</option>)}
      </select></label>
      {(kind === 'user' || kind === 'role') && <PolicySubjectPicker key={`${path}:${kind}`} path={path} kind={kind} value={subject} onChange={setSubject} disabled={busy} revision={revision} />}
    </div>}
    {(current || (creating && validSubject)) && <PolicyEditor key={`${selection}:${kind}:${subject?.id ?? ''}:${current?.version ?? 0}:${revision}`} policy={current ?? { version: 0, stages: [], expiry_minutes: null }} catalogue={false} policyPath={path} busy={busy} title={`${binding.source} source`} onSave={proposal => void run(async () => {
      const result = await api<CatalogueResponse>(accessSourcesPath(path), 'PUT', { ...proposal, ...binding });

 setSelection(null);

 return cataloguePolicySubmissionResult(result)
    })} />}
    {selection && <Button type='button' variant='outline' disabled={busy} onClick={() => setSelection(null)}>Close source editor</Button>}
    <p className='text-sm text-muted-foreground'>Inherited sources belong to the installed Main Portal or an authorized structural Organization parent. The server derives your governing entity and validates the exact child and subject jurisdiction. Source changes, including explicit user no-approval policies, require independent review only when the approval policy change configuration requires it.</p>
  </section>
}

function PolicySubjectPicker({ path, kind, value, onChange, disabled, revision }: { path: string; kind: 'user' | 'role'; value: PolicySubject | null; onChange: (subject: PolicySubject | null) => void; disabled: boolean; revision: number }) {
  const [search, setSearch] = useState('')
  const [page, setPage] = useState(1)
  const subjects = usePage<Page<PolicySubject>>(accessSubjectsPath(path, kind, search, page), revision)

  return <div className='space-y-2'>
    <label className='block text-sm'>Search by {kind === 'user' ? 'user code' : 'role name'}<Input disabled={disabled} maxLength={100} value={search} onChange={event => { setSearch(event.target.value); setPage(1) }} /></label>
    {value && <p className='text-sm'>Selected: {value.label}</p>}
    {subjects.loading && <p>Loading subjects…</p>}{subjects.error && <p role='alert'>{subjects.error}</p>}
      {malformedAlert(subjects.data?.data) && <p role='alert'>{MALFORMED_RESPONSE}</p>}
    <select aria-label={`Select ${kind}`} className='w-full rounded-md border bg-background p-2' disabled={disabled || subjects.loading} value={(toArray<PolicySubject>(subjects.data?.data) ?? []).some(row => row.id === value?.id) ? value?.id : ''} onChange={event => onChange((toArray<PolicySubject>(subjects.data?.data) ?? []).find(row => row.id === event.target.value) ?? null)}>
      <option value=''>Choose {kind}</option>{(toArray<PolicySubject>(subjects.data?.data) ?? []).map(row => <option value={row.id} key={row.id}>{row.label}</option>)}
    </select>
    <div className='flex items-center gap-2'><Button type='button' variant='outline' disabled={disabled || page === 1} onClick={() => setPage(old => old - 1)}>Previous</Button><span>Page {page}</span><Button type='button' variant='outline' disabled={disabled || !subjects.data?.next_page_url} onClick={() => setPage(old => old + 1)}>Next</Button></div>
    <p className='text-sm text-muted-foreground'>Only subjects in the selected business are listed. The server revalidates every policy change.</p>
  </div>
}

function PolicySection({ path, title, catalogue, revision, busy, run }: PolicySectionProps & { path: string; title: string; catalogue: boolean }) {
  const [policyOpen, setPolicyOpen] = useState(false)
  const policy = usePage<CataloguePolicy>(policyOpen ? path : null, revision)
  const policyQueue = usePage<CataloguePolicyRequest[]>(policyApprovalsPath(path), revision)

  return <section className='space-y-3 border-t pt-4'>
        <h2 className='font-medium'>{title}</h2>
        <Button variant='outline' disabled={busy} onClick={() => setPolicyOpen(value => !value)}>{policyOpen ? 'Close policy editor' : 'Open policy editor'}</Button>
        {policyOpen && <>{policy.loading && <p>Loading policy…</p>}{policy.error && <p role='alert'>{policy.error}</p>}
          {policy.data && <PolicyEditor key={`${policy.data.version}:${revision}`} policy={policy.data} catalogue={catalogue} policyPath={catalogue ? undefined : path} busy={busy} onSave={proposal => void run(async () => cataloguePolicySubmissionResult(await api<CatalogueResponse>(path, 'PUT', proposal)))} />}</>}
        <h3 className='font-medium'>Policy change requests</h3>
        <p className='text-sm text-muted-foreground'>Policy-change review is independent of the underlying action and does not grant policy editing authority.</p>
        {policyQueue.loading && <p>Loading requests…</p>}{policyQueue.error && <p role='alert'>{policyQueue.error}</p>}
        {malformedAlert(policyQueue.data) && <p role='alert'>{MALFORMED_RESPONSE}</p>}
        {toArray<CataloguePolicyRequest>(policyQueue.data)?.length === 0 && <p>No pending policy changes.</p>}
        {toArray<CataloguePolicyRequest>(policyQueue.data)?.map(row => <div key={row.id} className='space-y-2 rounded border p-3'>
          <dl className='grid gap-1 break-all text-sm'>
            <div><dt>Policy source</dt><dd>{row.payload.source ?? 'Business default'}</dd></div>
            {row.payload.source_id && <div><dt>Source ID</dt><dd>{row.payload.source_id}</dd></div>}
            {(row.payload.user_id || row.payload.role_id) && <div><dt>Subject ID</dt><dd>{row.payload.user_id ?? row.payload.role_id}</dd></div>}
            <div><dt>Expected policy version</dt><dd>{row.payload.expected_version}</dd></div>
            <div><dt>Proposed expiry (minutes)</dt><dd>{row.payload.expiry_minutes ?? 'No configured expiry'}</dd></div>
            {row.payload.cancel_pending && <div><dt>Pending role requests</dt><dd>Cancel pending requests for this business and operation after approval.</dd></div>}
            <div><dt>Reason</dt><dd>{row.payload.reason}</dd></div>
            <div><dt>Requester ID</dt><dd>{row.requester_id}</dd></div>
            <div><dt>Current approval stage</dt><dd>{row.stage + 1}</dd></div>
            {row.expires_at && <div><dt>Request expiry</dt><dd>{row.expires_at}</dd></div>}
          </dl>
          <p className='text-sm font-medium'>Proposed stages</p>
          {row.payload.stages.length === 0 && <p className='text-sm'>No stages in this source. Other applicable configured sources may still require approval.</p>}
          {row.payload.stages.map((stage, index) => <div className='break-all rounded border p-2 text-sm' key={index}>
            Stage {index + 1}: {stage.required} required<br />Users: {stage.reviewers.join(', ') || 'None'}<br />Roles: {stage.reviewer_roles?.join(', ') || 'None'}
          </div>)}
          <DecisionButtons busy={busy} eligible={row.can_decide} onDecision={decision => void run(async () => approvalResult((await api<{ status: string }>(policyDecisionPath(path, row.id), 'POST', { decision })).status))} />
        </div>)}
      </section>
}

function Editor({ row, busy, onCancel, onSave }: { row: Permission; busy: boolean; onCancel: () => void; onSave: (name: string, active: boolean, assignable: boolean, reason: string) => void }) {
  const [name, setName] = useState(row.name)
  const [active, setActive] = useState(Boolean(row.active))
  const [assignable, setAssignable] = useState(Boolean(row.assignable))
  const [reason, setReason] = useState('')
  const reasonRequired = catalogueReasonRequired(row, active, assignable)

  return <form className='space-y-3 rounded border p-3' onSubmit={event => { event.preventDefault(); if (!busy && (!reasonRequired || reason.trim())) onSave(name, active, assignable, reason) }}>
    <h2 className='font-medium'>Edit {row.name} · Version {row.version}</h2>
    <fieldset disabled={busy} className='space-y-3'>
      <label className='block text-sm'>Name<Input required maxLength={255} value={name} onChange={e => setName(e.target.value)} /></label>
      <label className='flex gap-2 text-sm'><input type='checkbox' checked={active} onChange={e => setActive(e.target.checked)} />Active</label>
      <label className='flex gap-2 text-sm'><input type='checkbox' checked={assignable} onChange={e => setAssignable(e.target.checked)} />Assignable</label>
      <div className='space-y-1'><p className='font-medium text-sm'>Supported entity types</p>
        <p className='text-sm'>{row.contexts.map(context => context.entity_kind).join(', ')}</p>
        <p className='text-sm text-muted-foreground'>Defined by the application. Not editable.</p>
      </div>
      <p className='text-sm text-muted-foreground'>Approval is configured separately by operation and business.</p>
      <label className='block text-sm'>Reason (required for availability changes)<Input required={reasonRequired} maxLength={1000} value={reason} onChange={e => setReason(e.target.value)} /></label>
      <p className='text-sm text-muted-foreground'>The server determines the required approval and eligible reviewers. A pending request does not update the catalogue.</p>
      <div className='flex gap-2'><Button type='submit' disabled={busy || (reasonRequired && !reason.trim())}>Submit change</Button><Button type='button' variant='outline' disabled={busy} onClick={onCancel}>Cancel</Button></div>
    </fieldset>
  </form>
}

function DecisionButtons({ busy, eligible, onDecision }: { busy: boolean; eligible: boolean; onDecision: (decision: 'approve' | 'reject') => void }) {
  return <>
    <div className='flex gap-2'>{(['approve', 'reject'] as const).map(decision => <Button key={decision} variant={decision === 'reject' ? 'destructive' : 'default'} disabled={busy || eligible !== true} onClick={() => { if (eligible === true) onDecision(decision) }}>{decision === 'approve' ? 'Approve' : 'Reject'}</Button>)}</div>
    {!eligible && <p className='text-sm text-muted-foreground'>Read only. You are not an eligible reviewer for this stage.</p>}
  </>
}

function PolicyEditor({ policy, catalogue, policyPath, busy, onSave, title = 'Business default' }: { policy: CataloguePolicy; catalogue: boolean; policyPath?: string; busy: boolean; title?: string; onSave: (proposal: CataloguePolicyProposal) => void }) {
  const [stages, setStages] = useState(() => policy.stages.map(stage => ({ required: stage.required, reviewers: stage.reviewers.join(', '), reviewer_roles: stage.reviewer_roles?.join(', ') ?? '' })))
  const [expiry, setExpiry] = useState(policy.expiry_minutes === null ? '' : String(policy.expiry_minutes))
  const [reason, setReason] = useState('')
  const [confirmed, setConfirmed] = useState(false)
  const [cancel, setCancel] = useState(false)
  const canCancel = policy.cancel_pending_editable === true

  function update(index: number, patch: Partial<{ required: number; reviewers: string; reviewer_roles: string }>) { setConfirmed(false); setStages(old => old.map((stage, i) => i === index ? { ...stage, ...patch } : stage)) }

  return <form className='space-y-3 rounded border p-3' onSubmit={event => { event.preventDefault(); if (!busy && confirmed) onSave({ ...cataloguePolicyProposal(policy, stages.map(stage => ({ required: stage.required, reviewers: reviewerIds(stage.reviewers), reviewer_roles: reviewerIds(stage.reviewer_roles) })), expiry, reason), risk_confirmed: true, ...policyCancellationFields(policy, cancel) }) }}>
    <h3 className='font-medium'>{title} · Version {policy.version}</h3>
    <fieldset disabled={busy} className='space-y-3'>
      {stages.map((stage, index) => <div className='space-y-2 rounded border p-3' key={index}>
        <h4 className='text-sm font-medium'>Stage {index + 1}</h4>
        <label className='block text-sm'>Required approvals<Input type='number' required min={1} max={10} value={stage.required} onChange={event => update(index, { required: Number(event.target.value) })} /></label>
        <label className='block text-sm'>Reviewer user IDs<Input value={stage.reviewers} onChange={event => update(index, { reviewers: event.target.value })} /></label>
        {(catalogue || policyPath) && <ReviewerPicker code={null} policyPath={policyPath} value={stage.reviewers} onChange={value => update(index, { reviewers: value })} disabled={busy} />}
        <label className='block text-sm'>Reviewer role IDs<Input value={stage.reviewer_roles} onChange={event => update(index, { reviewer_roles: event.target.value })} /></label>
        {(catalogue || policyPath) && <ReviewerPicker roles code={null} policyPath={policyPath ?? cataloguePolicyPath} value={stage.reviewer_roles} onChange={value => update(index, { reviewer_roles: value })} disabled={busy} />}
        <Button type='button' variant='outline' onClick={() => { setConfirmed(false); setStages(old => old.filter((_, i) => i !== index)) }}>Remove stage</Button>
      </div>)}
      <Button type='button' variant='outline' disabled={stages.length >= 10} onClick={() => { setConfirmed(false); setStages(old => [...old, { reviewers: '', reviewer_roles: '', required: 1 }]) }}>Add approval stage</Button>
      <label className='block text-sm'>Expiry minutes (optional)<Input type='number' min={1} max={525600} value={expiry} onChange={event => { setConfirmed(false); setExpiry(event.target.value) }} /></label>
      {canCancel && <label className='flex gap-2 text-sm'><input type='checkbox' checked={cancel} onChange={event => { setConfirmed(false); setCancel(event.target.checked) }} />Cancel pending requests for this role operation.</label>}
      <label className='block text-sm'>Reason<Input required maxLength={1000} value={reason} onChange={event => setReason(event.target.value)} /></label>
      <p role='alert' className='text-sm'>Changing or removing approval stages may allow authorized operations to execute directly and reduce independent review. Other applicable configured policies still apply.</p>
      <label className='flex gap-2 text-sm'><input type='checkbox' checked={confirmed} onChange={event => setConfirmed(event.target.checked)} />I understand and confirm the security implications.</label>
      <Button type='submit' disabled={busy || !confirmed}>Submit policy change</Button>
    </fieldset>
  </form>
}

function ReviewerPicker({ code, policyPath, value, onChange, disabled, roles = false }: { code: string | null; policyPath?: string; value: string; onChange: (value: string) => void; disabled: boolean; roles?: boolean }) {
  return <ReviewerCandidatePicker value={value} onChange={onChange} disabled={disabled} roles={roles}
    searchPath={(search, page) => roles ? policyReviewerRolesPath(policyPath ?? cataloguePolicyPath, search, page) : policyPath ? accessReviewersPath(policyPath, search, page) : catalogueReviewersPath(code, search, page)} />
}
