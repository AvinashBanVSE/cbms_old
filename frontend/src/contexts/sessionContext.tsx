'use client'

// React Imports
import { createContext, useCallback, useContext, useEffect, useMemo, useRef, useState } from 'react'
import type { ReactNode } from 'react'

/**
 * Authoritative frontend session state, derived from the existing backend session/authorization
 * contracts (`authorization-context` for identity and account state, `workspace-access` for the
 * installed Main Portal administration workspaces, mapping contexts and delegations).
 *
 * This is presentation state only. It never grants authority: every protected operation still
 * authorizes on the backend. The frontend uses it to gate navigation and hide unauthorized
 * content, not to decide permissions.
 */

export type AuthorizationContext = {
  identity: { id: string; code: string; email: string }
  account_state: string | null
  session_valid: boolean
  decisions: unknown[]
  provider_directory: unknown
  catalogue_version: number
}

export type WorkspaceAccess = {
  administration: string[]
  mapping_contexts: unknown[]
  delegations: unknown[]
}

export type SessionStatus =
  | 'establishing' // session/access state is being determined — never reveal protected content
  | 'unauthenticated' // no valid session
  | 'invalid' // expired, revoked or deactivated account/session
  | 'error' // authorization or service failure
  | 'authenticated' // fully authorized and resolved

export type SessionState = {
  status: SessionStatus
  context: AuthorizationContext | null
  workspace: WorkspaceAccess | null

  /** Effective administration workspaces the authenticated User may enter. */
  administration: string[]
  hasAdministration: (workspace: string) => boolean

  /** Re-read the authoritative session/authorization contracts. */
  refresh: () => Promise<void>

  /** End the session server-side and drop local presentation state. */
  logout: () => Promise<void>
}

const SessionContext = createContext<SessionState | null>(null)

async function readJson<T>(path: string, signal?: AbortSignal): Promise<T | null> {
  const response = await fetch(`/api/v1/${path}`, { credentials: 'include', cache: 'no-store', signal })

  if (!response.ok) return null

  return (await response.json()) as T
}

async function getCsrf(signal?: AbortSignal): Promise<string> {
  const csrf = await fetch('/api/v1/csrf', { credentials: 'include', cache: 'no-store', signal })

  if (!csrf.ok) throw new Error('Unable to initialize a secure session.')

  return ((await csrf.json()) as { token: string }).token
}

export function SessionProvider({ children }: { children: ReactNode }) {
  const [state, setState] = useState<{
    status: SessionStatus
    context: AuthorizationContext | null
    workspace: WorkspaceAccess | null
  }>({ status: 'establishing', context: null, workspace: null })

  const revision = useRef(0)

  const resolve = useCallback(async (signal?: AbortSignal) => {
    const current = ++revision.current

    try {
      // Session identity/account state and authorization workspaces are read from the two
      // authoritative read-only contracts. A missing identity means unauthenticated.
      const context = await readJson<AuthorizationContext>('authorization-context', signal)

      if (current !== revision.current) return

      if (!context || !context.identity) {
        setState({ status: 'unauthenticated', context: null, workspace: null })

        return
      }

      if (context.session_valid === false || (context.account_state !== null && context.account_state !== 'Active')) {
        setState({ status: 'invalid', context, workspace: null })

        return
      }

      const workspace = await readJson<WorkspaceAccess>('workspace-access', signal)

      if (current !== revision.current) return

      if (!workspace || !Array.isArray(workspace.administration)) {
        // Authenticated but the authorization projection is unavailable — surface a controlled
        // error rather than an empty workspace that would hide authorized navigation.
        setState({ status: 'error', context, workspace: null })

        return
      }

      setState({ status: 'authenticated', context, workspace })
    } catch {
      if (signal?.aborted || current !== revision.current) return

      setState({ status: 'error', context: null, workspace: null })
    }
  }, [])

  useEffect(() => {
    const controller = new AbortController()

    const task = window.setTimeout(() => void resolve(controller.signal), 0)

    return () => {
      window.clearTimeout(task)
      controller.abort()
    }
  }, [resolve])

  const refresh = useCallback(async () => {
    await resolve()
  }, [resolve])

  const logout = useCallback(async () => {
    try {
      const csrf = await getCsrf()

      await fetch('/api/v1/logout', {
        method: 'POST',
        credentials: 'include',
        cache: 'no-store',
        headers: { Accept: 'application/json', 'X-CSRF-TOKEN': csrf }
      })
    } finally {
      ++revision.current

      // Re-read the session contracts so any active session is revalidated rather than trusted.
      setState({ status: 'unauthenticated', context: null, workspace: null })
      void resolve()
    }
  }, [resolve])

  const value = useMemo<SessionState>(() => {
    const administration = state.workspace?.administration ?? []

    return {
      status: state.status,
      context: state.context,
      workspace: state.workspace,
      administration,
      hasAdministration: (workspace: string) => administration.includes(workspace),
      refresh,
      logout
    }
  }, [state, refresh, logout])

  return <SessionContext.Provider value={value}>{children}</SessionContext.Provider>
}

export function useSession(): SessionState {
  const context = useContext(SessionContext)

  if (!context) throw new Error('useSession must be used within a SessionProvider')

  return context
}
