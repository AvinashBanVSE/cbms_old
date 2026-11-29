'use client'

import type { FormEvent } from 'react'
import { useState } from 'react'

import { useSearchParams } from 'next/navigation'

import { Button } from '@/components/ui/button'
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card'
import { Input } from '@/components/ui/input'
import { api } from '@/views/apps/workspaces/client'

export default function IdentityVerificationPage() {
  const params = useSearchParams()
  const business = params.get('business')
  const [legalName, setLegalName] = useState('')
  const [evidenceReference, setEvidenceReference] = useState('')
  const [evidenceReviewed, setEvidenceReviewed] = useState(false)
  const [message, setMessage] = useState('')
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)

  async function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    setBusy(true)
    setMessage('')
    setError('')

    try {
      const identity = await api<{ id?: string }>('legal-identities', 'POST', { legal_name: legalName, evidence_reference: evidenceReference, evidence_reviewed: evidenceReviewed })

      if (business && identity.id) {
        await api(`businesses/${encodeURIComponent(business)}/legal-identity`, 'POST', { legal_identity_id: identity.id })
      }

      setMessage(business ? 'Legal identity verified and attached to the selected Business Entity.' : 'Legal identity submitted successfully.')
      setLegalName('')
      setEvidenceReference('')
      setEvidenceReviewed(false)
    } catch (cause) {
      setError(cause instanceof Error ? cause.message : 'The identity could not be submitted.')
    } finally {
      setBusy(false)
    }
  }

  return <div className='flex flex-col gap-6'><div><h1 className='text-2xl font-semibold'>Identity Verification</h1><p className='text-sm text-muted-foreground'>Create a legal identity after reviewing its supporting evidence.</p></div><Card><CardHeader><CardTitle>Submit legal identity</CardTitle></CardHeader><CardContent><form className='max-w-xl space-y-4' onSubmit={submit}><div className='space-y-2'><label className='text-sm font-medium' htmlFor='legal-name'>Legal name</label><Input id='legal-name' required value={legalName} onChange={event => setLegalName(event.target.value)} /></div><div className='space-y-2'><label className='text-sm font-medium' htmlFor='evidence-reference'>Evidence reference</label><Input id='evidence-reference' required value={evidenceReference} onChange={event => setEvidenceReference(event.target.value)} /></div><label className='flex items-center gap-2 text-sm'><input checked={evidenceReviewed} onChange={event => setEvidenceReviewed(event.target.checked)} type='checkbox' /> I reviewed the supporting evidence</label>{message && <p className='text-sm text-green-600'>{message}</p>}{error && <p role='alert' className='text-sm text-destructive'>{error}</p>}<Button disabled={busy || !evidenceReviewed} type='submit'>{busy ? 'Submitting…' : 'Submit for verification'}</Button></form></CardContent></Card></div>
}
