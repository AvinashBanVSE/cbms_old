'use client'

import { useState, type FormEvent } from 'react'

import { Button } from '@/components/ui/button'
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'

async function request(path: string, body: Record<string, string>) {
  const csrf = await fetch('/api/v1/csrf', { credentials: 'include', cache: 'no-store' })

  if (!csrf.ok) throw new Error('Unable to initialize the secure session.')
  const { token } = (await csrf.json()) as { token: string }

  const response = await fetch(`/api/v1/${path}`, {
    method: 'POST', credentials: 'include', cache: 'no-store',
    headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': token },
    body: JSON.stringify(body)
  })

  const result = (await response.json().catch(() => ({}))) as { message?: string; errors?: Record<string, string[]>; stage?: string }

  if (!response.ok) throw new Error(Object.values(result.errors ?? {}).flat()[0] || result.message || 'The request could not be completed.')

  return result
}

export default function AccountSetup() {
  const [code, setCode] = useState('')
  const [temporaryPassword, setTemporaryPassword] = useState('')
  const [password, setPassword] = useState('')
  const [confirmation, setConfirmation] = useState('')
  const [stage, setStage] = useState<'verify' | 'password'>('verify')
  const [message, setMessage] = useState('')
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)

  async function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    if (busy) return
    setBusy(true); setError(''); setMessage('')

    try {
      if (stage === 'verify') {
        await request('organization-setup/verify', { code: code.trim().toUpperCase(), temporary_password: temporaryPassword })
        setStage('password'); setMessage('Credential verified. Choose your permanent password.')
      } else {
        await request('organization-setup/complete', { password, password_confirmation: confirmation })
        setMessage('Account established. You can now sign in.')
      }
    } catch (cause) {
      setError(cause instanceof Error ? cause.message : 'The request could not be completed.')
    } finally { setBusy(false) }
  }

  return <main className='flex min-h-screen items-center justify-center p-6'><Card className='w-full max-w-lg'><CardHeader><CardTitle>Set up your CBM account</CardTitle></CardHeader><CardContent><form onSubmit={submit} className='space-y-5'>
    {stage === 'verify' ? <><div className='space-y-2'><Label htmlFor='setup-code'>User Code</Label><Input id='setup-code' required pattern='[A-Za-z]{2}[0-9]{4}' value={code} onChange={event => setCode(event.target.value)} /></div><div className='space-y-2'><Label htmlFor='temporary-password'>Temporary Password</Label><Input id='temporary-password' required minLength={32} maxLength={32} value={temporaryPassword} onChange={event => setTemporaryPassword(event.target.value)} /></div></> : <><div className='space-y-2'><Label htmlFor='new-password'>Permanent Password</Label><Input id='new-password' type='password' required minLength={15} value={password} onChange={event => setPassword(event.target.value)} /></div><div className='space-y-2'><Label htmlFor='password-confirmation'>Confirm Password</Label><Input id='password-confirmation' type='password' required value={confirmation} onChange={event => setConfirmation(event.target.value)} /></div></>}
    {error && <p role='alert' className='text-destructive text-sm'>{error}</p>}{message && <p role='status' className='text-sm text-green-600'>{message}</p>}<Button type='submit' disabled={busy}>{busy ? 'Saving...' : stage === 'verify' ? 'Verify credentials' : 'Set permanent password'}</Button>
  </form></CardContent></Card></main>
}
