'use client'

import { useState } from 'react'

import { Button } from '@/components/ui/button'
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card'
import { State, api, useObject } from './client'

type Setting = 'clock' | 'date_format' | 'week_start' | 'working_days' | 'negative_amount'
type Presentation = { business_id: string; scope: string; effective: Record<Setting, string | string[] | null> & { source: string; locked_by: string | null }; local: Record<Setting, string | string[] | null> & { override_allowed: boolean; locked: boolean; version: number }; upstream_lock: string | null; can_manage: boolean }

const SETTINGS: Array<{ key: Setting; title: string; options: string[] }> = [
  { key: 'clock', title: 'Time presentation', options: ['12-hour', '24-hour'] },
  { key: 'date_format', title: 'Calendar date format', options: ['day-month-year', 'year-month-day'] },
  { key: 'week_start', title: 'Calendar week start', options: ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'] },
  { key: 'negative_amount', title: 'Number presentation', options: ['minus', 'parentheses'] },
]

function PresentationSettings({ setting, revision, refresh }: { setting: typeof SETTINGS[number]; revision: number; refresh: () => void }) {
  const family = setting.key === 'clock' ? 'time' : setting.key === 'date_format' || setting.key === 'week_start' ? 'calendar' : 'number'
  const path = `global-business-settings/${family}-presentation${family === 'time' ? '' : `/${setting.key}`}`
  const result = useObject<Presentation>(path, revision)

  if (result.loading) return <Card><CardHeader><CardTitle>{setting.title}</CardTitle></CardHeader><CardContent><State loading error={undefined} empty={false}>{null}</State></CardContent></Card>
  if (result.error) return <Card><CardHeader><CardTitle>{setting.title}</CardTitle></CardHeader><CardContent><State loading={false} error={result.error} empty={false}>{null}</State></CardContent></Card>
  if (!result.value) return null

  return <PresentationEditor key={`${result.value.local.version}:${setting.key}`} setting={setting} data={result.value} refresh={refresh} />
}

function PresentationEditor({ setting, data, refresh }: { setting: typeof SETTINGS[number]; data: Presentation; refresh: () => void }) {
  const initial = data.local[setting.key]
  const [value, setValue] = useState(initial === null ? '' : Array.isArray(initial) ? initial.join(',') : initial)
  const [overrideAllowed, setOverrideAllowed] = useState(data.local.override_allowed)
  const [locked, setLocked] = useState(data.local.locked)
  const [busy, setBusy] = useState(false)
  const [message, setMessage] = useState('')
  const [error, setError] = useState('')

  const save = async () => {
    setBusy(true); setMessage(''); setError('')

    try {
      const payload = { [setting.key]: setting.key === 'working_days' ? value.split(',').map(day => day.trim()).filter(Boolean) : value || null, override_allowed: overrideAllowed, locked, expected_version: data.local.version }
      const family = setting.key === 'clock' ? 'time' : setting.key === 'date_format' || setting.key === 'week_start' ? 'calendar' : 'number'

      await api(`global-business-settings/${family}-presentation${family === 'time' ? '' : `/${setting.key}`}`, 'POST', payload)
      setMessage('Saved and audited.'); refresh()
    } catch (cause) { setError(cause instanceof Error ? cause.message : String(cause)) } finally { setBusy(false) }
  }

  return <Card><CardHeader><CardTitle>{setting.title}</CardTitle></CardHeader><CardContent className='space-y-3'><p className='text-sm'>Effective value: {Array.isArray(data.effective[setting.key]) ? (data.effective[setting.key] as string[]).join(', ') : data.effective[setting.key] ?? 'Locale default'} · Source: {data.effective.source}</p>{data.upstream_lock && <p className='text-sm text-muted-foreground'>Locked by governing context.</p>}<label className='block text-sm'>Value<input className='mt-1 block w-full rounded border bg-background p-2' disabled={busy || !data.can_manage || Boolean(data.upstream_lock)} value={value} onChange={event => setValue(event.target.value)} placeholder={setting.key === 'working_days' ? '1,2,3,4,5' : undefined} /></label><label className='flex gap-2 text-sm'><input type='checkbox' checked={overrideAllowed} disabled={busy || !data.can_manage} onChange={event => setOverrideAllowed(event.target.checked)} />Allow eligible downstream override</label><label className='flex gap-2 text-sm'><input type='checkbox' checked={locked} disabled={busy || !data.can_manage} onChange={event => setLocked(event.target.checked)} />Lock this platform value</label><Button disabled={busy || !data.can_manage} onClick={() => void save()}>Save {setting.title.toLowerCase()}</Button>{message && <p role='status' className='text-sm text-green-600'>{message}</p>}{error && <p role='alert' className='text-sm text-destructive'>{error}</p>}</CardContent></Card>
}

export default function BusinessSettings() {
  const result = useObject<Record<string, unknown>>('global-business-settings')
  const [revision, setRevision] = useState(0)
  const value = result.value ?? {}

  return <div className='flex flex-col gap-6'><div><h1 className='text-2xl font-semibold'>Global Business Settings</h1><p className='text-sm text-muted-foreground'>Stable platform defaults are read-only. Presentation settings use existing versioned, authorization-protected routes.</p></div><Card><CardHeader><CardTitle>Stable core and platform defaults</CardTitle></CardHeader><CardContent><State loading={result.loading} error={result.error} empty={!Object.keys(value).length}><div className='space-y-3'><pre className='overflow-x-auto rounded-md bg-muted p-4 text-sm'>{JSON.stringify(value, null, 2)}</pre><p className='text-sm text-muted-foreground'>Country, currency, timezone, measurement system and platform defaults remain immutable reference values.</p></div></State></CardContent></Card>{SETTINGS.map(setting => <PresentationSettings key={setting.key} setting={setting} revision={revision} refresh={() => setRevision(value => value + 1)} />)}</div>
}
