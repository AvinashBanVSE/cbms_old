'use client'

import { useEffect, useState } from 'react'

import { Button } from '@/components/ui/button'
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card'
import { api } from './client'
import { CreateBusinessForm } from './create-business'

type Business = { id: string; kind: string; professional_name: string; legal_name?: string | null; parent_id?: string | null; operational_state: string }
type Lifecycle = { state: string; version: number; allowed_transitions: string[] }

export function BusinessManagement({ kind, title, description }: { kind: 'Sub-Portal' | 'Organization' | 'Distributor' | 'Shop'; title: string; description: string }) {
  const [businesses, setBusinesses] = useState<Business[]>([])
  const [selected, setSelected] = useState<Business | null>(null)
  const [revision, setRevision] = useState(0)
  const [error, setError] = useState('')

  useEffect(() => {
    const controller = new AbortController()

    api<{ data?: Business[] }>('businesses', 'GET', undefined, controller.signal).then(payload => {
      if (!controller.signal.aborted) setBusinesses((payload.data ?? []).filter(row => row.kind === kind))
    }).catch(cause => {
      if (!controller.signal.aborted) setError(cause instanceof Error ? cause.message : 'Unable to read businesses.')
    })

    return () => controller.abort()
  }, [kind, revision])

  return <div className='flex flex-col gap-6'>
    <div><h1 className='text-2xl font-semibold'>{title}</h1><p className='text-sm text-muted-foreground'>{description}</p></div>
    <CreateBusinessForm initialKind={kind} onCreated={() => setRevision(value => value + 1)} />
    <Card><CardHeader><CardTitle>{businesses.length} {kind} records</CardTitle></CardHeader><CardContent>
      {error && <p role='alert' className='mb-3 text-sm text-destructive'>{error}</p>}
      {businesses.length === 0 ? <p className='text-sm text-muted-foreground'>No eligible {kind} records exist yet. Use the form above to create one.</p> : <div className='space-y-2'>{businesses.map(business => <button className='flex w-full items-center justify-between rounded border p-3 text-left hover:bg-muted' key={business.id} onClick={() => setSelected(business)} type='button'><span><span className='block font-medium'>{business.professional_name}</span><span className='text-xs text-muted-foreground'>{business.operational_state} · {business.id}</span></span><span className='text-sm text-muted-foreground'>Manage</span></button>)}</div>}
    </CardContent></Card>
    {selected && <BusinessAdministration business={selected} onClose={() => setSelected(null)} />}
  </div>
}

function BusinessAdministration({ business, onClose }: { business: Business; onClose: () => void }) {
  const [lifecycle, setLifecycle] = useState<Lifecycle | null>(null)
  const [target, setTarget] = useState('')
  const [reason, setReason] = useState('')
  const [message, setMessage] = useState('')
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)

  useEffect(() => {
    const controller = new AbortController()

    api<Lifecycle>(`businesses/${business.id}/lifecycle`, 'GET', undefined, controller.signal).then(value => {
      if (!controller.signal.aborted) setLifecycle(value)
    }).catch(cause => {
      if (!controller.signal.aborted) setError(cause instanceof Error ? cause.message : 'Lifecycle details are unavailable.')
    })

    return () => controller.abort()
  }, [business.id])

  async function transition() {
    if (!lifecycle || !target || !reason.trim()) return
    setBusy(true)
    setError('')
    setMessage('')

    try {
      const result = await api<{ status?: string }>(`businesses/${business.id}/lifecycle`, 'POST', { operation_id: crypto.randomUUID(), state: target, expected_version: lifecycle.version, reason })

      setMessage(result.status === 'pending' ? 'Lifecycle change submitted for approval.' : 'Lifecycle updated.')
      setTarget('')
      setReason('')
      setLifecycle(await api<Lifecycle>(`businesses/${business.id}/lifecycle`))
    } catch (cause) {
      setError(cause instanceof Error ? cause.message : 'Lifecycle change failed.')
    } finally {
      setBusy(false)
    }
  }

  return <Card><CardHeader><div className='flex items-center justify-between'><CardTitle>{business.professional_name} administration</CardTitle><Button onClick={onClose} variant='outline'>Close</Button></div></CardHeader><CardContent className='space-y-4'>
    <div className='grid gap-2 text-sm sm:grid-cols-2'><p><strong>Type:</strong> {business.kind}</p><p><strong>State:</strong> {lifecycle?.state ?? business.operational_state}</p><p><strong>Identifier:</strong> {business.id}</p><p><strong>Parent:</strong> {business.parent_id ?? 'None'}</p></div>
    {lifecycle && lifecycle.allowed_transitions.length > 0 && <div className='space-y-3 border-t pt-4'><h3 className='font-medium'>Lifecycle operations</h3><select className='w-full rounded-md border bg-transparent px-3 py-2 text-sm' onChange={event => setTarget(event.target.value)} value={target}><option value=''>Select a permitted transition</option>{lifecycle.allowed_transitions.map(value => <option key={value}>{value}</option>)}</select><input className='w-full rounded-md border bg-transparent px-3 py-2 text-sm' maxLength={500} onChange={event => setReason(event.target.value)} placeholder='Reason for this lifecycle operation' value={reason} /><Button disabled={busy || !target || !reason.trim()} onClick={() => void transition()}>Submit lifecycle change</Button></div>}
    <div className='border-t pt-4'><h3 className='font-medium'>Applicable administration</h3><p className='text-sm text-muted-foreground'>Users, roles, permissions, scope, restrictions, delegated access, notifications, commercial configuration, recovery, approvals, and audit operations remain backend-authorized for this exact business context.</p></div>
    {message && <p role='status' className='text-sm text-green-600'>{message}</p>}{error && <p role='alert' className='text-sm text-destructive'>{error}</p>}
  </CardContent></Card>
}
