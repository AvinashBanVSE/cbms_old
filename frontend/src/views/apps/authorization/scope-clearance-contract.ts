export type ClearanceSource = 'user' | 'role'
export type ScopeProfile = { selector: string; version: number; anchor_id: string; targets: string[]; exclusions: string[]; kinds: string[] }

export function clearanceBusinessesPath(source: ClearanceSource): string {
  return `authorization/clearance-businesses?source=${source}`
}

export function clearancePath(business: string, source: ClearanceSource): string {
  return `entities/${encodeURIComponent(business)}/clearances${source === 'role' ? '/role' : ''}`
}

export function clearanceListPath(business: string, source: ClearanceSource, list: 'candidates' | 'grants', page: number, search = ''): string {
  return `entities/${encodeURIComponent(business)}/clearances/${list}?source=${source}&page=${page}&search=${encodeURIComponent(search)}`
}

export function clearanceProposal(source: ClearanceSource, target: string, reason: string) {
  return { [source === 'role' ? 'role_id' : 'user_id']: target, reason: reason.trim() }
}

export function clearanceRevokePath(business: string, source: ClearanceSource, grant: string): string {
  return `entities/${encodeURIComponent(business)}/clearances/${source}/${encodeURIComponent(grant)}`
}

export function scopeProposal(profile: ScopeProfile, reason: string) {
  return { selector: profile.selector, targets: profile.selector === 'selected' ? profile.targets : [], exclusions: profile.exclusions,
    kinds: profile.selector === 'future' ? profile.kinds : [], expected_version: profile.version, reason: reason.trim() }
}

export function accessChangeResult(status: string): string {
  if (status === 'pending') return 'Request submitted for configured approval. No change applied yet.'
  if (status === 'executed') return 'Change applied.'

  return `Unexpected status: ${status}. Refresh before retrying.`
}
