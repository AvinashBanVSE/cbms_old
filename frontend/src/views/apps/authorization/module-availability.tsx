'use client'

import { useState } from 'react'

import { configurationSubmissionResult } from './catalogue-contract'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card'
import { Input } from '@/components/ui/input'
import { api, EntityPicker, usePage } from './client'
import type { Entity } from './client'

type TypeAvailability = { code: string; name: string; entity_kind: string; available: boolean; version: number }
type ModuleOverride = { code: string; name: string; type_available: boolean; decision: 'inherit' | 'grant' | 'restrict'; version: number; effective: boolean }

function TypeEditor({ row, refresh }: { row: TypeAvailability; refresh: () => void }) {
  const [available, setAvailable] = useState(row.available)
  const [reason, setReason] = useState('')
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')

  return <form className='space-y-2 rounded border p-3' onSubmit={async e => {
    e.preventDefault(); setBusy(true); setError('')

    try { const result = await api<{ status?: string; version?: number }>(`commercial/modules/${encodeURIComponent(row.code)}/availability/${encodeURIComponent(row.entity_kind)}`, 'PUT', { available, expected_version: row.version, reason });

 setError(configurationSubmissionResult(result)); refresh() }
    catch (failure) { setError(failure instanceof Error ? failure.message : String(failure)) }
    finally { setBusy(false) }
  }}>
    <h4 className='font-medium'>{row.name} · {row.entity_kind}</h4>
    <label className='flex gap-2'><input type='checkbox' checked={available} disabled={busy} onChange={e => setAvailable(e.target.checked)} />Make available for this supported entity type</label>
    <label>Reason<Input required maxLength={1000} value={reason} disabled={busy} onChange={e => setReason(e.target.value)} /></label>
    <Button type='submit' disabled={busy || row.available === available || !reason.trim()}>Save availability</Button>
    {error && <p role='alert'>{error}</p>}
  </form>
}

function OverrideEditor({ business, row, refresh }: { business: string; row: ModuleOverride; refresh: () => void }) {
  const [decision, setDecision] = useState(row.decision)
  const [reason, setReason] = useState('')
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')

  return <form className='space-y-2 rounded border p-3' onSubmit={async e => {
    e.preventDefault(); setBusy(true); setError('')

    try { const result = await api<{ status?: string; version?: number }>(`commercial/businesses/${business}/modules/${encodeURIComponent(row.code)}`, 'PUT', { decision, expected_version: row.version, reason });

 setError(configurationSubmissionResult(result)); refresh() }
    catch (failure) { setError(failure instanceof Error ? failure.message : String(failure)) }
    finally { setBusy(false) }
  }}>
    <h4 className='font-medium'>{row.name}</h4>
    <p className='text-sm'>Effective commercial availability: {row.effective ? 'Available' : 'Unavailable'}. {row.type_available ? '' : 'Disabled for this entity type.'}</p>
    <label>Commercial override<select className='block w-full rounded border bg-background p-2' disabled={busy} value={decision} onChange={e => { const value = e.target.value;

 if (value === 'inherit' || value === 'grant' || value === 'restrict') setDecision(value) }}><option value='inherit'>Use subscription and add-ons</option><option value='grant' disabled={!row.type_available}>Complimentary grant</option><option value='restrict'>Restrict availability</option></select></label>
    <label>Reason<Input required maxLength={1000} value={reason} disabled={busy} onChange={e => setReason(e.target.value)} /></label>
    <Button type='submit' disabled={busy || row.decision === decision || !reason.trim() || (decision === 'grant' && !row.type_available)}>Save override</Button>
    {error && <p role='alert'>{error}</p>}
  </form>
}

function Overrides({ business, revision }: { business: string; revision: number }) {
  const [localRevision, setLocalRevision] = useState(0)
  const result = usePage<{ data: ModuleOverride[] }>(`commercial/businesses/${business}/modules`, revision + localRevision)

  return <div className='space-y-2'>
    {result.error && <p role='alert'>{result.error}</p>}
    {result.data?.data.length === 0 && <p>No implemented modules support this business type.</p>}
    {result.data?.data.map(row => <OverrideEditor key={`${row.code}:${row.version}:${row.type_available}`} business={business} row={row} refresh={() => setLocalRevision(v => v + 1)} />)}
  </div>
}

export function ModuleAvailabilitySettings() {
  const [revision, setRevision] = useState(0)
  const [entity, setEntity] = useState<Entity | null>(null)
  const catalogue = usePage<{ data: TypeAvailability[] }>('commercial/modules', revision)


  // The authoritative endpoint checks Main Portal commercial management authority.
  if (!catalogue.data) return null

  return <Card><CardHeader><CardTitle>Module availability and entitlements</CardTitle></CardHeader><CardContent className='space-y-3'>
    <p className='text-sm'>Only development-registered modules and supported entity types are listed. Commercial availability does not assign user permissions.</p>
    {catalogue.data.data.length === 0 && <p>No developed business modules are registered.</p>}
    {catalogue.data.data.map(row => <TypeEditor key={`${row.code}:${row.entity_kind}:${row.version}`} row={row} refresh={() => setRevision(v => v + 1)} />)}
    {catalogue.data.data.length > 0 && <><EntityPicker value={entity} onChange={setEntity} discoveryPath='commercial/module-businesses' />{entity && <Overrides key={entity.id} business={entity.id} revision={revision} />}</>}
  </CardContent></Card>
}
