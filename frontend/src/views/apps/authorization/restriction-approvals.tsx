'use client'

import { useState, useRef } from 'react'

import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card'
import { Button } from '@/components/ui/button'
import { api, EntityPicker, usePage } from './client'
import type { Entity } from './client'
import { canDecideRestriction, restrictionPath } from './restriction-contract'
import type { RestrictionDecision, RestrictionRow } from './restriction-contract'
import { approvalResult } from './approval-contract'
import { permissionNames } from './access-operation-contract'

export function RestrictionApprovalsApp() {
  const [entity, setEntity] = useState<Entity | null>(null)
  const [busy, setBusy] = useState(false)

  return <Card>
    <CardHeader><CardTitle>Restriction approvals</CardTitle></CardHeader>
    <CardContent className='space-y-4'>
      <EntityPicker value={entity} onChange={setEntity} disabled={busy} />
      {entity && <Queue key={entity.id} entity={entity} busy={busy} setBusy={setBusy} />}
    </CardContent>
  </Card>
}

function Queue({ entity, busy, setBusy }: { entity: Entity; busy: boolean; setBusy: (value: boolean) => void }) {
  const [revision, setRevision] = useState(0)
  const [message, setMessage] = useState('')
  const [failure, setFailure] = useState('')
  const submitting = useRef(false)
  const { data, error, loading } = usePage<{ data: RestrictionRow[] }>(restrictionPath(entity.id), revision)

  async function decide(row: RestrictionRow, decision: RestrictionDecision) {
    if (submitting.current || !canDecideRestriction(row, entity.id, busy)) return
    submitting.current = true
    setBusy(true)
    setMessage('')
    setFailure('')

    try {
      const result = await api<{ status: string }>(restrictionPath(entity.id, row.id), 'POST', { decision })

      setMessage(approvalResult(result.status))
    } catch (e) {
      setFailure(e instanceof Error ? e.message : String(e))
    } finally {
      setRevision(value => value + 1)
      submitting.current = false
      setBusy(false)
    }
  }

  return <div className='space-y-3'>
    <Button variant='outline' disabled={busy || loading} onClick={() => setRevision(value => value + 1)}>Refresh</Button>
    {loading && <p>Loading requests…</p>}
    {error && <p role='alert'>{error}</p>}
    {data?.data.length === 0 && <p>No pending requests.</p>}
    {data?.data.map(row => <section key={row.id} className='space-y-2 rounded border p-3'>
      <h3 className='font-medium'>{row.operation === 'remove' ? 'Remove deny' : row.operation === 'expiry' ? 'Schedule deny expiry' : 'Save deny exception'} · {permissionNames([row.action], row.permission_labels)}</h3>
      <dl className='grid gap-1 break-all text-sm'>
        <div><dt className='font-medium'>Beneficiary user code</dt><dd>{row.user_code}</dd></div>
        <div><dt className='font-medium'>Requester user code</dt><dd>{row.requester_code}</dd></div>
        <div><dt className='font-medium'>Approval stage</dt><dd>{row.stage + 1}/{row.stages.length}</dd></div>
        <div><dt className='font-medium'>Reason</dt><dd>{row.payload.reason}</dd></div>
        {row.payload.target_id && <div><dt className='font-medium'>Target record ID</dt><dd>{row.payload.target_id}</dd></div>}
        {row.payload.selector && <div><dt className='font-medium'>Selector</dt><dd>{row.payload.selector}</dd></div>}
        {row.payload.target_ids && <div><dt className='font-medium'>Selected record IDs</dt><dd><ul>{row.payload.target_ids.map(id => <li key={id}>{id}</li>)}</ul></dd></div>}
        {row.payload.scope && <div><dt className='font-medium'>Scope</dt><dd>{row.payload.scope}</dd></div>}
        {row.payload.expected_version !== undefined && <div><dt className='font-medium'>Expected version</dt><dd>{row.payload.expected_version}</dd></div>}
        {row.payload.expires_at && <div><dt className='font-medium'>Proposed expiry</dt><dd>{row.payload.expires_at}</dd></div>}
        {row.expires_at && <div><dt className='font-medium'>Request expiry</dt><dd>{row.expires_at}</dd></div>}
      </dl>
      <div className='flex gap-2'>
        <Button disabled={!canDecideRestriction(row, entity.id, busy)} onClick={() => void decide(row, 'approve')}>Approve</Button>
        <Button variant='destructive' disabled={!canDecideRestriction(row, entity.id, busy)} onClick={() => void decide(row, 'reject')}>Reject</Button>
      </div>
      {!row.can_decide && <p className='text-sm text-muted-foreground'>Read only. You are not an eligible reviewer for this stage.</p>}
    </section>)}
    {failure && <p role='alert'>{failure}</p>}
    <p role='status'>{message}</p>
  </div>
}
