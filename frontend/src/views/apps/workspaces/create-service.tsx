'use client'

import type { FormEvent} from 'react';
import { useState } from 'react'

import { Button } from '@/components/ui/button'
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card'
import { Input } from '@/components/ui/input'
import { api } from './client'

const CATEGORIES = ['A1', 'A2', 'A3', 'A4', 'B1', 'B2', 'B3', 'B4', 'B5', 'B6', 'B7', 'C1', 'C2', 'C3', 'C4']
const SCOPES = ['Ecosystem-wide', 'Service Provider-scoped', 'Tenant-scoped', 'Business-context-scoped']

export function CreateServiceForm({ onCreated }: { onCreated?: () => void }) {
  const [category, setCategory] = useState(CATEGORIES[0])
  const [name, setName] = useState('')
  const [purpose, setPurpose] = useState('')
  const [scopes, setScopes] = useState<string[]>([SCOPES[0]])
  const [busy, setBusy] = useState(false)
  const [message, setMessage] = useState('')
  const [error, setError] = useState('')

  async function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    setBusy(true)
    setMessage('')
    setError('')

    try {
      await api('services', 'POST', { category, name, purpose, scopes })
      setMessage(`Service "${name}" created in category ${category}.`)
      setName('')
      setPurpose('')
      onCreated?.()
    } catch (cause) {
      setError(cause instanceof Error ? cause.message : 'The service could not be created.')
    } finally {
      setBusy(false)
    }
  }

  return <Card><CardHeader><CardTitle>Create platform service</CardTitle></CardHeader><CardContent>
    <form className='space-y-4' onSubmit={submit}>
      <div className='space-y-2'>
        <label className='block text-sm font-medium' htmlFor='service-category'>Category</label>
        <select className='w-full rounded-md border bg-transparent px-3 py-2 text-sm' id='service-category' onChange={event => setCategory(event.target.value)} value={category}>
          {CATEGORIES.map(value => <option key={value} value={value}>{value}</option>)}
        </select>
      </div>
      <div className='space-y-2'>
        <label className='block text-sm font-medium' htmlFor='service-name'>Name</label>
        <Input id='service-name' onChange={event => setName(event.target.value)} required value={name} />
      </div>
      <div className='space-y-2'>
        <label className='block text-sm font-medium' htmlFor='service-purpose'>Purpose</label>
        <Input id='service-purpose' onChange={event => setPurpose(event.target.value)} required value={purpose} />
      </div>
      <div className='space-y-2'>
        <span className='block text-sm font-medium'>Scopes</span>
        {SCOPES.map(scope => <label className='flex items-center gap-2 text-sm' key={scope}><input checked={scopes.includes(scope)} onChange={event => { setScopes(current => event.target.checked ? [...current, scope] : current.filter(value => value !== scope)) }} type='checkbox' /> {scope}</label>)}
      </div>
      {message && <p className='text-sm text-green-600'>{message}</p>}
      {error && <p role='alert' className='text-sm text-destructive'>{error}</p>}
      <Button disabled={busy || scopes.length === 0} type='submit'>{busy ? 'Creating…' : 'Create service'}</Button>
    </form>
  </CardContent></Card>
}
