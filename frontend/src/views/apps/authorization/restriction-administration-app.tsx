'use client'

import { useState } from 'react'

import { Card, CardHeader, CardTitle, CardContent } from '@/components/ui/card'
import { EntityPicker, usePage } from './client'
import type { Entity } from './client'
import { RestrictionAdministration } from './restriction-administration'

type RoleCatalogue = { data: string[]; labels: Record<string, string>; deniable: string[]; inactive: string[] }

// AUTH-15: restriction administration entry point. Independent of the reviewer inbox — a
// manager configures restrictions here; independent reviewers decide them there.
export function RestrictionAdministrationApp({ initialEntity }: { initialEntity?: Entity } = {}) {
  const [entity, setEntity] = useState<Entity | null>(initialEntity ?? null)
  const [busy, setBusy] = useState(false)
  const catalogue = usePage<RoleCatalogue>(entity ? `entities/${entity.id}/roles/catalogue` : null)

  return <Card>
    <CardHeader><CardTitle>Restriction administration</CardTitle></CardHeader>
    <CardContent className='space-y-4'>
      <EntityPicker value={entity} onChange={setEntity} disabled={busy} />
      {entity && <RestrictionAdministration key={entity.id} entity={entity} catalogue={catalogue.data} busy={busy} setBusy={setBusy} />}
    </CardContent>
  </Card>
}
