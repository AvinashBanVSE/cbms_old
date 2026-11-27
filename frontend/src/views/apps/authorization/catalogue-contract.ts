export type Permission = {
  id: string; code: string; name: string; active: boolean; assignable: boolean; version: number
  contexts: { entity_kind: string; workspace: string | null }[]
}
export type CatalogueProposal = {
  name: string; active: boolean; assignable: boolean; expected_version: number; reason?: string
}
export type CatalogueRequest = {
  id: string; requester_id: string; status: string; stage: number; expires_at: string | null; can_decide: boolean
  payload: CatalogueProposal & { code: string }
}
export type CatalogueResponse = { data?: Permission; status?: string; id?: string; version?: number; stage_count?: number }
export const cataloguePath = 'authorization/permissions'
export const catalogueApprovalsPath = `${cataloguePath}/approvals`
export const cataloguePolicyPath = `${cataloguePath}/policy`
export function policyApprovalsPath(path: string): string { return `${path}/approvals` }
export function policyDecisionPath(path: string, id: string): string { return `${policyApprovalsPath(path)}/${encodeURIComponent(id)}/decision` }
export const cataloguePolicyApprovalsPath = policyApprovalsPath(cataloguePolicyPath)

// Stable API operation identifiers only; business applicability is decided by the server.
export const accessPolicyOperations = {
  account_provision: 'Account provisioning', account_restore: 'Account restoration',
  direct_access: 'Direct permission access', delegate_access: 'Access delegation'
} as const
export type AccessPolicyOperation = keyof typeof accessPolicyOperations
export const configurationOperations = {
  notification_configuration_change: 'Notification configuration changes',
  module_availability_change: 'Module availability changes',
  module_override_change: 'Module entitlement override changes'
} as const
export type ConfigurationOperation = keyof typeof configurationOperations
export const typedApprovalOperations = { ...configurationOperations, account_recovery: 'Account recovery' } as const
export type TypedApprovalOperation = keyof typeof typedApprovalOperations
export const policyEditorOperations = { ...accessPolicyOperations, assign: 'Role assignment', revoke: 'Role revocation', edit: 'Assigned role changes', deny_remove: 'Deny removal', deny_expiry: 'Deny expiry scheduling', deny_exception: 'Deny exception changes', scope: 'Scope changes', user_clearance: 'User clearance elevation', role_clearance: 'Role clearance elevation', approval_policy_change: 'Approval policy changes', ...typedApprovalOperations } as const

export function configurationTargetsPath(operation: TypedApprovalOperation): string {
  return `authorization/configuration-targets/${encodeURIComponent(operation)}`
}

export function configurationRequestsPath(business: string, operation: TypedApprovalOperation): string {
  return `authorization/configuration-requests/${encodeURIComponent(business)}/${encodeURIComponent(operation)}`
}

export function recoverySubmissionPath(entity: { id: string; kind: string; tenant_id?: string | null }): string | null {
  if (entity.kind === 'Sub-Portal') return `providers/${encodeURIComponent(entity.id)}/users/recover`
  if (entity.kind === 'Organization' && entity.tenant_id) return `tenants/${encodeURIComponent(entity.tenant_id)}/organization-users/recover`

  return null
}

export function recoverySubmissionResult(result: { status?: string; delivery?: string }): string {
  if (result.status === 'pending') return 'Recovery requested. No credentials changed until approved.'
  if (result.delivery === 'sent') return 'Recovery initiated. Credentials sent.'
  if (result.delivery === 'failed') return 'Recovery initiated, but delivery failed. Use authorized recovery again when eligible.'

  return 'Unexpected response. Refresh before continuing.'
}

export function configurationSubmissionResult(result: { status?: string; version?: number }): string {
  if (result.status === 'pending') return 'Request submitted. The current settings remain in force until approved.'
  if (result.status === undefined && typeof result.version === 'number') return 'Configuration saved.'

  return 'Unexpected response. Refresh before continuing.'
}

export type PolicyEditorOperation = keyof typeof policyEditorOperations

export function accessPolicyTargetsPath(operation: PolicyEditorOperation): string {
  return `authorization/operation-policy-targets/${encodeURIComponent(operation)}`
}

export function accessPolicyPath(business: string, operation: PolicyEditorOperation): string {
  return `authorization/operation-policies/${encodeURIComponent(business)}/${encodeURIComponent(operation)}`
}

export type CataloguePolicyStage = { reviewers: string[]; reviewer_roles?: string[]; required: number }
export type CataloguePolicy = { governing_editable?: boolean; cancel_pending_editable?: boolean; version: number; stages: CataloguePolicyStage[]; expiry_minutes: number | null }
export type CataloguePolicyProposal = { expected_version: number; stages: CataloguePolicyStage[]; expiry_minutes: number | null; reason: string; risk_confirmed?: boolean; cancel_pending?: boolean }
export type PolicySourceKind = 'inherited' | 'user' | 'role'
export type PolicySource = CataloguePolicy & { id: string; source: PolicySourceKind; governing_business_id: string; user_id: string | null; role_id: string | null; explicit_no_approval: boolean }
export type SourceBinding = { source: PolicySourceKind; source_id?: string; user_id?: string; role_id?: string }
export type CataloguePolicyRequest = Omit<CatalogueRequest, 'payload'> & { payload: CataloguePolicyProposal & Partial<SourceBinding> & { governing_business_id?: string } }
export type PolicySubject = { id: string; label: string }

export function accessSubjectsPath(path: string, source: 'user' | 'role', search: string, page: number): string {
  return `${path}/subjects?source=${source}&search=${encodeURIComponent(search)}&page=${page}`
}

export function accessReviewersPath(path: string, search: string, page: number): string {
  return `${path}/reviewers?search=${encodeURIComponent(search)}&page=${page}`
}

export type PolicyReviewerRole = { id: string; label: string; business_id: string }

export function policyReviewerRolesPath(path: string, search: string, page: number): string {
  return `${path}/reviewer-roles?search=${encodeURIComponent(search)}&page=${page}`
}

export function accessSourcesPath(path: string): string { return `${path}/sources` }

export function sourceBinding(source: PolicySourceKind, subject: string, id?: string): SourceBinding {
  return { source, ...(id ? { source_id: id } : {}), ...(source === 'user' ? { user_id: subject } : source === 'role' ? { role_id: subject } : {}) }
}

export function cataloguePolicyDecisionPath(id: string): string { return policyDecisionPath(cataloguePolicyPath, id) }
export type CatalogueReviewer = { id: string; code: string }

export function catalogueReviewersPath(code: string | null, search: string, page: number): string {
  return `${cataloguePath}/reviewers?${code === null ? '' : `code=${encodeURIComponent(code)}&`}search=${encodeURIComponent(search)}&page=${page}`
}

export function reviewerIds(input: string): string[] { return [...new Set(input.split(/[\s,]+/).filter(Boolean))] }

export function cataloguePolicyProposal(policy: CataloguePolicy, stages: CataloguePolicyStage[], expiry: string, reason: string): CataloguePolicyProposal {
  return { expected_version: policy.version, stages, expiry_minutes: expiry === '' ? null : Number(expiry), reason: reason.trim() }
}

export function policyCancellationFields(policy: CataloguePolicy, cancel: boolean): { cancel_pending?: boolean } {
  return policy.cancel_pending_editable === true ? { cancel_pending: cancel } : {}
}

export function cataloguePolicySubmissionResult(result: CatalogueResponse): string {
  if (result.status === 'pending') return 'Policy change submitted. The existing policy remains in force until approved.'
  if (result.status === undefined && typeof result.version === 'number' && typeof result.stage_count === 'number') return 'Policy configuration saved.'

  return 'Unexpected response. Refresh before continuing.'
}

export function catalogueEditPath(code: string): string { return `${cataloguePath}/${encodeURIComponent(code)}` }
export function catalogueDecisionPath(id: string): string { return `${catalogueApprovalsPath}/${encodeURIComponent(id)}/decision` }


// Form guidance only; the server remains the authoritative validator.
export function catalogueReasonRequired(row: Permission, active: boolean, assignable: boolean): boolean {
  return active !== Boolean(row.active) || assignable !== Boolean(row.assignable)
}

export function catalogueProposal(row: Permission, name: string, active: boolean, assignable: boolean, reason: string): CatalogueProposal {
  return { name, active, assignable, expected_version: row.version,
    ...(reason.trim() ? { reason: reason.trim() } : {}) }
}

export function catalogueSubmissionResult(result: CatalogueResponse): string {
  if (result.status === 'pending') return 'Request submitted. No catalogue change applied until approved.'
  if (result.data && result.status === undefined) return 'Catalogue updated.'

  return 'Unexpected response. Refresh before continuing.'
}
