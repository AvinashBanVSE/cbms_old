export type RestrictionDecision = 'approve' | 'reject'
export type RestrictionRow = {
  id: string; business_id: string; user_id: string; requester_id: string; user_code: string; requester_code: string; action: string; permission_labels: Record<string, string>
  operation: 'remove' | 'expiry' | 'exception_save'; stage: number; stages: unknown[]
  can_decide: boolean; expires_at: string | null
  payload: { reason: string; target_id?: string; target_ids?: string[]; selector?: string; scope?: string; expires_at?: string | null; expected_version?: number }
}

export function restrictionPath(business: string, change?: string): string {
  const root = `entities/${encodeURIComponent(business)}/roles/restrictions/approvals`

  return change === undefined ? root : `${root}/${encodeURIComponent(change)}/decision`
}

export function canDecideRestriction(row: RestrictionRow, business: string, busy: boolean): boolean {
  return !busy && row.business_id === business && row.can_decide === true
}

// Administration side: the manager's own restriction writes (D1 deny governance).
export type DenyRow = {
  id: string; user_id: string; user_code: string; action: string; reason: string; expires_at: string | null
}

export type DenyExceptionRow = {
  id: string; user_id: string; action: string; scope: string; selector: string | null; target_id: string | null
  target_ids?: string[]; active: boolean; expires_at: string | null; version: number
}

export function denyAdministrationPath(business: string): string {
  return `entities/${encodeURIComponent(business)}/roles/denies`
}

export function denyCandidatesPath(business: string, page: number, search: string): string {
  return `entities/${encodeURIComponent(business)}/roles/denies/candidates?page=${page}&search=${encodeURIComponent(search)}`
}

export function denyRowPath(business: string, deny: string): string {
  return `entities/${encodeURIComponent(business)}/roles/denies/${encodeURIComponent(deny)}`
}

export function denyExpiryPath(business: string, deny: string): string {
  return `entities/${encodeURIComponent(business)}/roles/denies/${encodeURIComponent(deny)}/expiry`
}

export function denyExceptionPath(business: string): string {
  return `entities/${encodeURIComponent(business)}/roles/denies/exceptions`
}

export function denyExceptionRowPath(business: string, exception: string): string {
  return `entities/${encodeURIComponent(business)}/roles/denies/exceptions/${encodeURIComponent(exception)}`
}

export type ExceptionDraft = {
  action: string; scope: 'record' | 'selector'; target_id: string; selector: 'selected'; target_ids: string[]
  reason: string; expected_version: number; expires_at: string | null
}
