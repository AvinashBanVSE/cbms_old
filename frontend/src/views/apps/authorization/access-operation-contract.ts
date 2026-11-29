import type { AccessPolicyOperation } from './catalogue-contract'

// Exact browser API bindings. Jurisdiction, action validity and approval are server decisions.
export type AccessBinding =
  | { operation: 'account_provision'; business: string; tenant: string | null }
  | { operation: 'account_restore'; tenant: string; code: string }
  | { operation: 'account_restore'; tenant: null; business: string; code: string }
  | { operation: 'direct_access'; tenant: string; business: string; code: string }
  | { operation: 'delegate_access'; tenant: string; business: string }
export type { AccessPolicyOperation }
export type DirectAccess = { associated: boolean; in_scope: boolean; actions: string[] }
export type RevocableDelegation = { id: string; code: string; allowed_actions: string[]; inactive_actions: string[]; starts_at: string; ends_at: string }
export type AccountState = { state: string; allowed_transitions: string[] }
export type AccessRequest = {
  id: string; status: string; stage: number; can_decide: boolean; requester_id: string; expires_at: string | null
  payload: { reason: string; code?: string; expected_state?: string; state?: string; before?: DirectAccess; after?: DirectAccess | { actions: string[]; minutes: number }; plan?: { business_id: string; tenant_id: string | null; email: string; actions: string[]; mode: string } }
}
export type AccessResponse = Partial<DirectAccess & AccountState> & { status?: string; id?: string; user_code?: string; delivery?: string; grant_id?: string; ends_at?: string }

export function accessActionTargetPath(operation: AccessPolicyOperation): string {
  return `authorization/access-action-targets/${encodeURIComponent(operation)}`
}

export function accessActionUsersPath(operation: AccessPolicyOperation, business: string): string {
  return `${accessActionTargetPath(operation)}/${encodeURIComponent(business)}/users`
}

export type AccessPermissionCatalogue = { data: string[]; labels: Record<string, string>; inactive: string[]; can_execute?: boolean; removable?: string[]; scope_editable?: boolean }
export type CredentialPolicy = { mode: 'temporary_password' | 'otp' | 'both' | null; source: string | null }

export function credentialPolicyPath(tenant: string): string {
  return `tenants/${encodeURIComponent(tenant)}/credential-policy`
}

export function credentialReissuePath(tenant: string): string {
  return `tenants/${encodeURIComponent(tenant)}/organization-users/reissue`
}

export function accessActionPermissionsPath(binding: AccessBinding): string | null {
  return binding.operation === 'account_restore' ? null : `${accessActionTargetPath(binding.operation)}/${encodeURIComponent(binding.business)}/permissions`
}

export function permissionNames(actions: string[], labels: Record<string, string> = {}): string {
  return actions.map(action => Object.hasOwn(labels, action) && typeof labels[action] === 'string' && labels[action].trim() ? labels[action] : 'Unavailable permission').join(', ') || 'None'
}

export function accessActionReviewersPath(operation: AccessPolicyOperation, business: string, code: string | null, search: string, page: number): string {
  const params = new URLSearchParams({ search, page: String(page) })

  if (code !== null) params.set('code', code)

  return `${accessActionTargetPath(operation)}/${encodeURIComponent(business)}/reviewers?${params}`
}

export function accessPaths(binding: AccessBinding): { submit: string; inbox: string; current: string | null } {
  const segment = encodeURIComponent

  if (binding.operation === 'account_provision') {
    if (binding.tenant === null) {
      const submit = `providers/${segment(binding.business)}/users`

      return { submit, inbox: `${submit}/provisioning-approvals`, current: null }
    }

    const submit = `tenants/${segment(binding.tenant)}/organization-users`

    return { submit, inbox: `${submit}/provisioning-approvals/${segment(binding.business)}`, current: null }
  }

  if (binding.operation === 'account_restore' && binding.tenant === null) {
    const submit = `providers/${segment(binding.business)}/users/${segment(binding.code)}/lifecycle`

    return { submit, inbox: `${submit}/approvals`, current: submit }
  }

  const tenant = `tenants/${segment(binding.tenant)}`

  const submit = binding.operation === 'delegate_access' ? `${tenant}/businesses/${segment(binding.business)}/access-delegations`
    : binding.operation === 'direct_access' ? `${tenant}/organization-users/${segment(binding.code)}/business-access/${segment(binding.business)}`
      : `${tenant}/organization-users/${segment(binding.code)}/lifecycle`

  return { submit, inbox: `${submit}/approvals`, current: binding.operation === 'delegate_access' ? null : submit }
}

export function delegationListPath(binding: Extract<AccessBinding, { operation: 'delegate_access' }>, page: number): string {
  return `${accessPaths(binding).submit}?page=${page}`
}

export function delegationRevocationPath(grant: string): string {
  return `organization-access-delegations/${encodeURIComponent(grant)}/revoke`
}

export function accessDecisionPath(binding: AccessBinding, id: string): string {
  return `${accessPaths(binding).inbox}/${encodeURIComponent(id)}/decision`
}

export function accessSubmissionResult(result: AccessResponse): string {
  if (result.status === 'revoked') return 'Delegation revoked.'
  if (result.status === 'pending') return 'Request submitted. No requested access changes have been applied. Await independent approval.'
  if (result.status !== undefined && result.status !== 'approved') return 'Unexpected response. Refresh before continuing.'
  if (typeof result.user_code === 'string') return `Account created: ${result.user_code}. ${result.delivery === 'sent' ? 'Setup delivery sent.' : result.delivery === 'failed' ? 'Setup delivery failed. Use the authorized reissue workflow.' : 'Check setup delivery status.'}`
  if (typeof result.grant_id === 'string') return 'Delegation created.'
  if (typeof result.state === 'string') return `Account state: ${result.state}.`
  if (typeof result.associated === 'boolean' && typeof result.in_scope === 'boolean' && Array.isArray(result.actions)) return 'Direct access updated.'

  return 'Unexpected response. Refresh before continuing.'
}
