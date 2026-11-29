'use client'

import { useEffect, type ReactNode } from 'react'

import { useRouter } from 'next/navigation'

import { Button } from '@/components/ui/button'
import { Skeleton } from '@/components/ui/skeleton'
import { useSession } from '@/contexts/sessionContext'

/**
 * Frontend authenticated-access boundary for the operational workspace.
 *
 * Presentation gate only: it hides protected content while session state is unresolved and routes
 * unauthenticated/invalid sessions to the login flow. It does not authorize operations — the
 * backend remains the single enforcement authority for every protected request.
 *
 * Authentication failure (no session), authorization failure (deactivated/revoked) and service
 * failure (context unavailable) are surfaced distinctly so a service outage is never presented as
 * a successful empty workspace.
 */
export default function AuthGate({ children }: { children: ReactNode }) {
  const { status, refresh } = useSession()
  const router = useRouter()

  const unauthenticated = status === 'unauthenticated' || status === 'invalid'

  useEffect(() => {
    if (!unauthenticated) return

    // `invalid` (expired/revoked) signals why the User is being returned to sign in.
    router.replace(status === 'invalid' ? '/pages/auth/login-v3?reason=invalid' : '/pages/auth/login-v3')
  }, [unauthenticated, status, router])

  if (unauthenticated) {
    return (
      <div className='flex size-full min-h-[60vh] items-center justify-center'>
        <p role='status' className='text-sm text-muted-foreground'>
          Your session is not active. Redirecting to sign in…
        </p>
      </div>
    )
  }

  if (status === 'establishing') {
    // Never render protected content while the session/access state is still being established.
    return (
      <div className='flex size-full min-h-[60vh] flex-col gap-4 p-6' aria-busy='true' aria-label='Establishing session'>
        <Skeleton className='h-8 w-64' />
        <Skeleton className='h-4 w-full max-w-120' />
        <div className='grid gap-4 sm:grid-cols-2 lg:grid-cols-4'>
          {Array.from({ length: 4 }).map((_, index) => (
            <Skeleton key={index} className='h-28' />
          ))}
        </div>
      </div>
    )
  }

  if (status === 'error') {
    return (
      <div className='flex size-full min-h-[60vh] flex-col items-center justify-center gap-4 text-center'>
        <div className='space-y-2'>
          <p className='text-lg font-semibold'>Workspace unavailable</p>
          <p className='text-sm text-muted-foreground'>
            The authorization service did not return a valid workspace. Protected content is not shown.
          </p>
        </div>
        <div className='flex gap-2'>
          <Button onClick={() => void refresh()}>Try again</Button>
          <Button variant='outline' onClick={() => router.push('/pages/auth/login-v3')}>
            Sign in
          </Button>
        </div>
      </div>
    )
  }

  return <>{children}</>
}
