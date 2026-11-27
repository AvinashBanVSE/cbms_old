'use client'

import { useState } from 'react'

import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card'
import { Button } from '@/components/ui/button'
import { api, EntityPicker, Pager, usePage } from '@/views/apps/authorization/client'
import type { Entity, Page } from '@/views/apps/authorization/client'
import { permissionNames } from '@/views/apps/authorization/access-operation-contract'

type RequestRow = { id: string; role_name: string; user_code: string | null; requester_code: string; stage: number; stages: unknown[]; operation: 'assign' | 'edit' | 'revoke'; reason: string | null; can_decide: boolean; permission_labels: Record<string, string>; edit_payload: { name: string; actions: string[]; grant_actions: string[] } | null }

export function RoleApprovalsApp() {
  const [entity, setEntity] = useState<Entity | null>(null)
  const [busy, setBusy] = useState(false)

  return <Card><CardHeader><CardTitle>Role change approvals</CardTitle></CardHeader><CardContent className='space-y-4'><p className='text-sm text-muted-foreground'>Assignment and assigned-role change reviews require separate permissions. Only eligible current reviewers can decide a request.</p><EntityPicker value={entity} onChange={setEntity} disabled={busy} />{entity && <Queue key={entity.id} entity={entity} busy={busy} setBusy={setBusy} />}</CardContent></Card>
}

function Queue({ entity, busy, setBusy }: { entity: Entity; busy: boolean; setBusy: (v: boolean) => void }) {
  const [page, setPage] = useState(1)
  const [revision, setRevision] = useState(0)
  const [message, setMessage] = useState('')
  const path = `entities/${entity.id}/roles/approvals`
  const { data, error, loading } = usePage<Page<RequestRow>>(`${path}?page=${page}`, revision)

  async function decide(id: string, decision: string) { setBusy(true); setMessage('');

 try { const result = await api<{ status: string }>(`${path}/${id}/decision`, 'POST', { decision });

 setMessage(result.status === 'pending' ? 'Vote recorded. Further approval required.' : `Request ${result.status}.`); setRevision(v => v + 1) } catch (e) { setMessage(e instanceof Error ? e.message : String(e)) } finally { setBusy(false) } }

  return <div className='space-y-3'>{loading && <p>Loading…</p>}{error && <p role='alert'>{error}</p>}{data?.data.length === 0 && <p>No pending requests.</p>}{data?.data.map(row => <div key={row.id} className='space-y-2 rounded border p-3'><h3 className='font-medium'>{row.role_name} · {row.operation === 'revoke' ? 'Revocation' : row.operation === 'edit' ? 'Edit' : 'Assignment'}</h3><p>Requester: {row.requester_code} {row.user_code && `· User: ${row.user_code}`} · Stage {row.stage + 1}/{row.stages.length}</p>{row.reason && <p>Reason: {row.reason}</p>}{row.edit_payload && <p>Proposed name: {row.edit_payload.name} · Actions: {permissionNames(row.edit_payload.actions, row.permission_labels)} · Grant limits: {permissionNames(row.edit_payload.grant_actions, row.permission_labels)}</p>}<div className='flex gap-2'><Button disabled={busy || !row.can_decide} onClick={() => void decide(row.id, 'approve')}>Approve</Button><Button variant='destructive' disabled={busy || !row.can_decide} onClick={() => void decide(row.id, 'reject')}>Reject</Button></div></div>)}<Pager page={page} setPage={setPage} data={data} /><p role='status'>{message}</p></div>
}
