'use client'

import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card'
import { State, useObject } from './client'

export default function BusinessSettings() {
  const result = useObject<Record<string, unknown>>('global-business-settings')
  const value = result.value ?? {}

  return <div className='flex flex-col gap-6'><div><h1 className='text-2xl font-semibold'>Global Business Settings</h1><p className='text-sm text-muted-foreground'>Authoritative platform defaults and reference data.</p></div><Card><CardHeader><CardTitle>Current settings</CardTitle></CardHeader><CardContent><State loading={result.loading} error={result.error} empty={!Object.keys(value).length}><pre className='overflow-x-auto rounded-md bg-muted p-4 text-sm'>{JSON.stringify(value, null, 2)}</pre></State></CardContent></Card></div>
}
