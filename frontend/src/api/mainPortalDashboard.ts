'use client'

/**
 * Typed client for the Main Portal Dashboard projection (`main-portal-dashboard` contract).
 *
 * Read-only. Every section is independently authorized on the backend; a section the acting User
 * cannot see is omitted (`null`) rather than reported as zero, so the frontend never fabricates
 * business data. Approvals and activity here are visibility only — decision authority remains the
 * backend's.
 */

export type DashboardBusinessOverview = {
  sub_portals: number
  organizations: number
  distributors: number
  shops: number
}

export type DashboardApproval = {
  id: string
  operation: string
  requester_id: string
  can_decide: boolean
  created_at: string
}

export type DashboardActivity = {
  action: string
  subject_id: string | null
  recorded_at: string
}

export type DashboardPayload = {
  context: { business_id: string; kind: 'Main Portal' }
  business_overview: DashboardBusinessOverview | null
  pending_approvals: DashboardApproval[]
  recent_activity: DashboardActivity[] | null
  presentation: {
    clock: string
    date_format: string
    currency: string
  }
}

export async function fetchMainPortalDashboard(signal?: AbortSignal): Promise<DashboardPayload> {
  const response = await fetch('/api/v1/main-portal-dashboard', { credentials: 'include', cache: 'no-store', signal })

  if (!response.ok) throw new Error(`Unable to load the Main Portal workspace (${response.status}).`)

  return (await response.json()) as DashboardPayload
}
