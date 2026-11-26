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
