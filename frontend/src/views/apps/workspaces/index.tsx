'use client'

import { useState } from 'react'

import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card'
import { State, usePagedList } from './client'
import { CreateBusinessForm } from './create-business'
import { CreateServiceForm } from './create-service'

type Row = Record<string, unknown>
type Config = { title: string; description: string; endpoint: string; columns: Array<[string, string]> }

const configs: Record<string, Config> = {
  services: { title: 'Service Catalogue', description: 'Authoritative platform services available to the Main Portal.', endpoint: 'services', columns: [['name', 'Name'], ['category', 'Category'], ['purpose', 'Purpose']] },
  businesses: { title: 'Business Structure', description: 'Authorized business entities and their current lifecycle state.', endpoint: 'businesses', columns: [['professional_name', 'Name'], ['kind', 'Type'], ['operational_state', 'State'], ['verified_legal_name', 'Verified legal name']] },
  commercial: { title: 'Commercial', description: 'Commercial accounts, plans, subscriptions and entitlements.', endpoint: 'commercial?section=accounts', columns: [['code', 'Code'], ['name', 'Name'], ['state', 'State']] },
  'provider-users': { title: 'Provider Users', description: 'Provider organizations available to the current authority.', endpoint: 'provider-organizations', columns: [['professional_name', 'Organization'], ['operational_state', 'State']] },
  'audit-trail': { title: 'Audit Trail', description: 'Authorized, immutable activity history for the Main Portal.', endpoint: 'audit-trail', columns: [['action', 'Action'], ['actor_id', 'Actor'], ['subject_id', 'Subject'], ['recorded_at', 'Recorded at']] }
}

export function WorkspaceList({ kind }: { kind: keyof typeof configs }) {
  const config = configs[kind]
  const [revision, setRevision] = useState(0)
  const result = usePagedList<Row>(config.endpoint, revision)
  const rows = result.rows ?? []

  return <div className='flex flex-col gap-6'>
    <div><h1 className='text-2xl font-semibold'>{config.title}</h1><p className='text-sm text-muted-foreground'>{config.description}</p></div>
    {kind === 'businesses' && <CreateBusinessForm onCreated={() => setRevision(value => value + 1)} />}
    {kind === 'services' && <CreateServiceForm onCreated={() => setRevision(value => value + 1)} />}
    <Card><CardHeader><CardTitle>{rows.length} records</CardTitle></CardHeader><CardContent><State loading={result.loading} error={result.error} empty={!rows.length}><div className='overflow-x-auto'><table className='w-full text-sm'><thead><tr className='border-b text-left'>{config.columns.map(([, label]) => <th className='px-3 py-2 font-medium' key={label}>{label}</th>)}</tr></thead><tbody>{rows.map((row, index) => <tr className='border-b last:border-0' key={String(row.id ?? row.tenant_id ?? index)}>{config.columns.map(([field]) => <td className='px-3 py-3' key={field}>{String(row[field] ?? '—')}</td>)}</tr>)}</tbody></table></div></State></CardContent></Card>
  </div>
}
