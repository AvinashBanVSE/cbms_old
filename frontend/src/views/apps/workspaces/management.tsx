'use client'

import { useEffect, useState } from 'react'
import type { ReactNode } from 'react'

import { useRouter } from 'next/navigation'

import { Button } from '@/components/ui/button'
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card'
import { AccessOperations } from '@/views/apps/authorization/access-operations'
import { LiveClearancesApp } from '@/views/apps/authorization/clearances'
import { BusinessLifecycleSettings } from '@/views/apps/authorization/business-lifecycle'
import { LiveRolesApp } from '@/views/apps/authorization/roles'
import { LiveScopesApp } from '@/views/apps/authorization/scopes'
import { RestrictionAdministrationApp } from '@/views/apps/authorization/restriction-administration-app'
import { api, toArray } from './client'
import { CreateBusinessForm } from './create-business'

type Business = { id: string; kind: string; professional_name: string; legal_name?: string | null; parent_id?: string | null; tenant_id?: string | null; operational_state: string }
type Lifecycle = { state: string; version: number; allowed_transitions: string[] }
type Panel = 'overview' | 'identity' | 'users' | 'authorization' | 'scope' | 'restrictions' | 'clearance' | 'delegation' | 'lifecycle' | 'settings' | 'notifications' | 'commercial'

export function BusinessManagement({ kind, title, description }: { kind: 'Sub-Portal' | 'Organization' | 'Distributor' | 'Shop'; title: string; description: string }) {
  const [businesses, setBusinesses] = useState<Business[] | null>(null)
  const [selected, setSelected] = useState<Business | null>(null)
  const [revision, setRevision] = useState(0)
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState('')

  useEffect(() => {
    const controller = new AbortController()

    api<{ data?: unknown }>('businesses', 'GET', undefined, controller.signal).then(payload => {
      if (controller.signal.aborted) return

      const rows = toArray<Business>(payload.data)

      if (rows === null) {
        setBusinesses(null)
        setError('Malformed business directory response. Refresh before retrying.')
      } else {
        setBusinesses(rows.filter(row => row.kind === kind))
      }
    }).catch(cause => {
      if (!controller.signal.aborted) {
        setBusinesses(null)
        setError(cause instanceof Error ? cause.message : 'Unable to read businesses.')
      }
    }).finally(() => {
      if (!controller.signal.aborted) setLoading(false)
    })

    return () => controller.abort()
  }, [kind, revision])

  const rows = businesses ?? []

  return <div className='flex flex-col gap-6'>
    <div><h1 className='text-2xl font-semibold'>{title}</h1><p className='text-sm text-muted-foreground'>{description}</p></div>
    <CreateBusinessForm initialKind={kind} onCreated={() => setRevision(value => value + 1)} />
    <Card><CardHeader><CardTitle>{loading ? `Loading ${kind} records…` : `${rows.length} ${kind} records`}</CardTitle></CardHeader><CardContent>
      {error && <p role='alert' className='mb-3 text-sm text-destructive'>{error}</p>}
      {!loading && !error && rows.length === 0 && <p className='text-sm text-muted-foreground'>No eligible {kind} records exist yet. Use the form above to create one.</p>}
      {!loading && !error && rows.length > 0 && <div className='space-y-2'>{rows.map(business => <button className='flex w-full items-center justify-between rounded border p-3 text-left hover:bg-muted' key={business.id} onClick={() => setSelected(business)} type='button'><span><span className='block font-medium'>{business.professional_name}</span><span className='text-xs text-muted-foreground'>{business.operational_state} · {business.id}</span></span><span className='text-sm text-muted-foreground'>Manage</span></button>)}</div>}
    </CardContent></Card>
    {selected && <BusinessAdministration business={selected} onClose={() => setSelected(null)} />}
  </div>
}

function BusinessAdministration({ business, onClose }: { business: Business; onClose: () => void }) {
  const router = useRouter()
  const [lifecycle, setLifecycle] = useState<Lifecycle | null>(null)
  const [panel, setPanel] = useState<Panel>('overview')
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
    <nav aria-label='Business administration sections' className='flex flex-wrap gap-2 border-y py-3'>{(['overview', 'identity', 'users', 'authorization', 'scope', 'restrictions', 'clearance', 'delegation', 'lifecycle', 'settings', 'notifications', 'commercial'] as Panel[]).map(value => <Button key={value} type='button' variant={panel === value ? 'default' : 'outline'} onClick={() => setPanel(value)}>{value[0].toUpperCase() + value.slice(1)}</Button>)}</nav>
    {panel === 'overview' && <div className='space-y-3'><h3 className='font-medium'>Business overview and ownership</h3><p className='text-sm text-muted-foreground'>Operating context: Main Portal. Selected target: {business.professional_name}. Selecting this record does not change ownership, impersonate a user, or expand authority.</p><p className='text-sm'>Legal name: {business.legal_name ?? 'Not recorded'}</p><p className='text-sm'>Ownership and account associations are governed by the backend business and tenant contracts.</p>{lifecycle && lifecycle.allowed_transitions.length > 0 && <div className='space-y-3 border-t pt-4'><h3 className='font-medium'>Lifecycle operations</h3><select className='w-full rounded-md border bg-transparent px-3 py-2 text-sm' onChange={event => setTarget(event.target.value)} value={target}><option value=''>Select a permitted transition</option>{lifecycle.allowed_transitions.map(value => <option key={value}>{value}</option>)}</select><input className='w-full rounded-md border bg-transparent px-3 py-2 text-sm' maxLength={500} onChange={event => setReason(event.target.value)} placeholder='Reason for this lifecycle operation' value={reason} /><Button disabled={busy || !target || !reason.trim()} onClick={() => void transition()}>Submit lifecycle change</Button></div>}</div>}
    {panel === 'identity' && <ContextPanel title='Business Identity'><Button type='button' variant='outline' onClick={() => router.push(`/apps/identity-verification?business=${encodeURIComponent(business.id)}`)}>Open Identity Verification</Button></ContextPanel>}
    {panel === 'users' && <ContextPanel title='Users and Accounts'><AccessOperations initialEntity={{ id: business.id, professional_name: business.professional_name, kind: business.kind, tenant_id: business.tenant_id }} /></ContextPanel>}
    {panel === 'authorization' && <ContextPanel title='Roles and Permissions'><LiveRolesApp initialEntity={{ id: business.id, professional_name: business.professional_name, kind: business.kind }} /></ContextPanel>}
    {panel === 'scope' && <ContextPanel title='Scope Administration'><LiveScopesApp /></ContextPanel>}
    {panel === 'restrictions' && <ContextPanel title='Restrictions and Direct Deny'><RestrictionAdministrationApp initialEntity={{ id: business.id, professional_name: business.professional_name, kind: business.kind }} /></ContextPanel>}
    {panel === 'clearance' && <ContextPanel title='Sensitive Data Clearance'><LiveClearancesApp initialEntity={{ id: business.id, professional_name: business.professional_name, kind: business.kind }} /></ContextPanel>}
    {panel === 'delegation' && <ContextPanel title='Delegated Access'><AccessOperations initialEntity={{ id: business.id, professional_name: business.professional_name, kind: business.kind, tenant_id: business.tenant_id }} /></ContextPanel>}
    {panel === 'lifecycle' && <ContextPanel title='Lifecycle and Approvals'><BusinessLifecycleSettings initialEntity={{ id: business.id, professional_name: business.professional_name, kind: business.kind }} /></ContextPanel>}
    {panel === 'settings' && <ContextPanel title='Business Settings'><Button type='button' variant='outline' onClick={() => router.push(`/apps/global-business-settings?business=${encodeURIComponent(business.id)}`)}>Open Business Settings</Button></ContextPanel>}
    {panel === 'notifications' && <ContextPanel title='Notifications'><Button type='button' variant='outline' onClick={() => router.push(`/apps/notification-settings?business=${encodeURIComponent(business.id)}`)}>Open Notification Settings</Button></ContextPanel>}
    {panel === 'commercial' && <ContextPanel title='Commercial Administration'><Button type='button' variant='outline' onClick={() => router.push(`/apps/commercial?business=${encodeURIComponent(business.id)}`)}>Open Commercial Administration</Button></ContextPanel>}
    {message && <p role='status' className='text-sm text-green-600'>{message}</p>}{error && <p role='alert' className='text-sm text-destructive'>{error}</p>}
  </CardContent></Card>
}

function ContextPanel({ title, children }: { title: string; children: ReactNode }) {
  return <section className='space-y-3 border-t pt-4'><h3 className='font-medium'>{title}</h3><p className='text-sm text-muted-foreground'>Target: this selected Business Entity. The embedded operation screen independently revalidates authority, scope, clearance, lifecycle, and approval eligibility.</p>{children}</section>
}
