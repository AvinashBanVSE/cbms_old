'use client'

import type { FormEvent} from 'react';
import { useCallback, useEffect, useMemo, useState } from 'react'

import { Button } from '@/components/ui/button'
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card'
import { Input } from '@/components/ui/input'
import { api, toArray } from './client'

type Entity = { id: string; kind: string; professional_name: string; operational_state: string; owners?: Array<{ owner_id: string; name: string }> }

const KINDS = [
  { value: 'Sub-Portal', label: 'Sub-Portal', hint: 'Requires a verified legal name and at least one owner.' },
  { value: 'Organization', label: 'Organization', hint: 'Requires a verified legal name, an owner, and an active Main Portal or Sub-Portal service provider.' },
  { value: 'Distributor', label: 'Distributor', hint: 'Requires a direct Parent Organization; inherits its owner set.' },
  { value: 'Shop', label: 'Shop', hint: 'Requires a direct Parent Organization; inherits its owner set.' }
] as const

export function CreateBusinessForm({ onCreated, initialKind = 'Organization' }: { onCreated?: (entity: Entity) => void; initialKind?: (typeof KINDS)[number]['value'] }) {
  const [kind, setKind] = useState<(typeof KINDS)[number]['value']>(initialKind)
  const [professionalName, setProfessionalName] = useState('')
  const [legalName, setLegalName] = useState('')
  const [parentId, setParentId] = useState('')
  const [providerId, setProviderId] = useState('')
  const [newOwnerName, setNewOwnerName] = useState('')
  const [busy, setBusy] = useState(false)
  const [message, setMessage] = useState('')
  const [error, setError] = useState('')
  const [createdId, setCreatedId] = useState<string | null>(null)
  const [directory, setDirectory] = useState<Entity[] | null>(null)

  const needsLegal = kind === 'Sub-Portal' || kind === 'Organization'
  const needsParent = kind === 'Distributor' || kind === 'Shop'
  const needsProvider = kind === 'Organization'
  const needsOwner = kind === 'Sub-Portal' || kind === 'Organization'

  const eligibleParents = useMemo(() => (directory ?? []).filter(entity => entity.kind === 'Organization' && entity.operational_state !== 'Closed'), [directory])
  const eligibleProviders = useMemo(() => (directory ?? []).filter(entity => (entity.kind === 'Main Portal' || entity.kind === 'Sub-Portal') && entity.operational_state === 'Active'), [directory])

  const loadDirectory = useCallback(async () => {
    if (directory !== null) return

    try {
      const page = await api<{ data?: unknown }>('businesses')

      setDirectory(toArray<Entity>(page.data) ?? [])
    } catch (cause) {
      setError(cause instanceof Error ? cause.message : 'The business directory could not be read.')
    }
  }, [directory])

  function selectKind(value: (typeof KINDS)[number]['value']) {
    setKind(value)
    setParentId('')
    setProviderId('')
    setLegalName('')
    setNewOwnerName('')
    setCreatedId(null)
    setMessage('')
    setError('')
    void loadDirectory()
  }

  useEffect(() => {
    if (needsParent || needsProvider) {
      const task = window.setTimeout(() => void loadDirectory(), 0)

      return () => window.clearTimeout(task)
    }
  }, [loadDirectory, needsParent, needsProvider])

  async function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    setBusy(true)
    setMessage('')
    setError('')
    setCreatedId(null)
    const payload: Record<string, unknown> = { kind, professional_name: professionalName }

    if (needsLegal) payload.legal_name = legalName
    if (needsParent) payload.parent_id = parentId
    if (needsProvider) payload.provider_id = providerId
    if (needsOwner && newOwnerName.trim() !== '') payload.new_owner_name = newOwnerName

    try {
      const result = await api<{ id: string }>('businesses', 'POST', payload)

      setCreatedId(result.id)
      setMessage(`${kind} "${professionalName}" created. Its identifier is ${result.id}.`)
      setProfessionalName('')
      setLegalName('')
      setNewOwnerName('')
      onCreated?.({ id: result.id, kind, professional_name: professionalName, operational_state: kind === 'Sub-Portal' ? 'Active' : 'Draft' })
    } catch (cause) {
      setError(cause instanceof Error ? cause.message : 'The business could not be created.')
    } finally {
      setBusy(false)
    }
  }

  return <Card><CardHeader><CardTitle>Create business entity</CardTitle></CardHeader><CardContent>
    <form className='space-y-4' onSubmit={submit}>
      <div className='space-y-2'>
        <label className='block text-sm font-medium' htmlFor='business-kind'>Entity type</label>
        <select className='w-full rounded-md border bg-transparent px-3 py-2 text-sm' id='business-kind' onChange={event => selectKind(event.target.value as (typeof KINDS)[number]['value'])} value={kind}>
          {KINDS.map(option => <option key={option.value} value={option.value}>{option.label}</option>)}
        </select>
        <p className='text-sm text-muted-foreground'>{KINDS.find(option => option.value === kind)?.hint}</p>
      </div>
      <div className='space-y-2'>
        <label className='block text-sm font-medium' htmlFor='professional-name'>Professional name</label>
        <Input id='professional-name' onChange={event => setProfessionalName(event.target.value)} required value={professionalName} />
      </div>
      {needsLegal && <div className='space-y-2'>
        <label className='block text-sm font-medium' htmlFor='legal-name'>Legal name</label>
        <Input id='legal-name' onChange={event => setLegalName(event.target.value)} required value={legalName} />
      </div>}
      {needsParent && <div className='space-y-2'>
        <label className='block text-sm font-medium' htmlFor='parent-id'>Parent Organization</label>
        <select className='w-full rounded-md border bg-transparent px-3 py-2 text-sm' id='parent-id' onChange={event => setParentId(event.target.value)} required value={parentId}>
          <option value=''>Select an active Organization</option>
          {eligibleParents.map(entity => <option key={entity.id} value={entity.id}>{entity.professional_name}</option>)}
        </select>
        {directory !== null && eligibleParents.length === 0 && <p className='text-sm text-destructive'>No eligible Organization is available. Create an Organization before adding a Distributor or Shop.</p>}
      </div>}
      {needsProvider && <div className='space-y-2'>
        <label className='block text-sm font-medium' htmlFor='provider-id'>Service Provider</label>
        <select className='w-full rounded-md border bg-transparent px-3 py-2 text-sm' id='provider-id' onChange={event => setProviderId(event.target.value)} required value={providerId}>
          <option value=''>Select an active Main Portal or Sub-Portal</option>
          {eligibleProviders.map(entity => <option key={entity.id} value={entity.id}>{entity.professional_name} ({entity.kind})</option>)}
        </select>
      </div>}
      {needsOwner && <div className='space-y-2'>
        <label className='block text-sm font-medium' htmlFor='new-owner-name'>Owner name</label>
        <Input id='new-owner-name' onChange={event => setNewOwnerName(event.target.value)} placeholder='Recorded owner of this entity' value={newOwnerName} />
      </div>}
      {message && <p className='text-sm text-green-600'>{message}</p>}
      {createdId && <p className='text-sm text-muted-foreground'>Next: open the entity to complete verification, lifecycle, and administration.</p>}
      {error && <p role='alert' className='text-sm text-destructive'>{error}</p>}
      <Button disabled={busy} type='submit'>{busy ? 'Creating…' : `Create ${kind}`}</Button>
    </form>
  </CardContent></Card>
}
