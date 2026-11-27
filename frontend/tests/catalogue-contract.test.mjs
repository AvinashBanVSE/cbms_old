import test from 'node:test'
import assert from 'node:assert/strict'

import { catalogueEditPath, catalogueDecisionPath, catalogueProposal, catalogueReasonRequired, catalogueSubmissionResult, cataloguePolicyPath, cataloguePolicyDecisionPath, cataloguePolicyProposal, policyCancellationFields, cataloguePolicySubmissionResult, catalogueReviewersPath, accessPolicyTargetsPath, accessPolicyPath, policyDecisionPath, policyApprovalsPath, accessSourcesPath, accessSubjectsPath, accessReviewersPath, policyReviewerRolesPath, sourceBinding } from '../src/views/apps/authorization/catalogue-contract.ts'
import { approvalResult } from '../src/views/apps/authorization/approval-contract.ts'

test('catalogue edit and decision paths bind the exact identifier', () => {
  assert.equal(catalogueEditPath('mapping.initiate'), 'authorization/permissions/mapping.initiate')
  assert.equal(catalogueDecisionPath('a/b'), 'authorization/permissions/approvals/a%2Fb/decision')
})
test('proposal freezes version and submits only writable fields', () => {
  const row = { version: 7, code: 'mapping.initiate', contexts: [] }

  assert.deepEqual(catalogueProposal(row, 'Mapping', true, false, ' Restore '), { name: 'Mapping', active: true, assignable: false, expected_version: 7, reason: 'Restore' })
  assert.deepEqual(catalogueProposal(row, 'Mapping', false, false, ''), { name: 'Mapping', active: false, assignable: false, expected_version: 7 })
})
test('pending and invalidated changes do not claim catalogue update', () => {
  assert.match(catalogueSubmissionResult({ status: 'pending', id: 'request' }), /No catalogue change applied/)
  assert.match(catalogueSubmissionResult({ status: 'unexpected', data: {} }), /Unexpected/)
  assert.equal(catalogueSubmissionResult({ data: {} }), 'Catalogue updated.')
  assert.match(approvalResult('invalidated'), /No expansion applied/)
})

test('policy decisions use a different endpoint from permission expansion', () => {
  assert.equal(cataloguePolicyPath, 'authorization/permissions/policy')
  assert.equal(cataloguePolicyDecisionPath('a/b'), 'authorization/permissions/policy/approvals/a%2Fb/decision')
  assert.notEqual(cataloguePolicyDecisionPath('a/b'), catalogueDecisionPath('a/b'))
})
test('policy proposals bind the observed version and preserve empty optional defaults', () => {
  const policy = { version: 2, stages: [], expiry_minutes: null }

  assert.deepEqual(cataloguePolicyProposal(policy, [], '', ' Review '), { expected_version: 2, stages: [], expiry_minutes: null, reason: 'Review' })
  const stages = [{ reviewers: ['a'], reviewer_roles: ['role'], required: 2 }]

  assert.deepEqual(cataloguePolicyProposal(policy, stages, '15', 'Review'), { expected_version: 2, stages, expiry_minutes: 15, reason: 'Review' })
})
test('policy submission cannot claim that a pending policy is applied', () => {
  assert.match(cataloguePolicySubmissionResult({ status: 'pending' }), /existing policy remains in force/)
  assert.match(cataloguePolicySubmissionResult({ status: 'approved' }), /Unexpected/)
  assert.match(cataloguePolicySubmissionResult({ version: 3, stage_count: 0 }), /saved/i)
})

test('reviewer lookup is bound to exact permission or policy context', () => {
  assert.equal(catalogueReviewersPath('mapping.initiate', 'ZZ', 2), 'authorization/permissions/reviewers?code=mapping.initiate&search=ZZ&page=2')
  assert.equal(catalogueReviewersPath(null, '', 1), 'authorization/permissions/reviewers?search=&page=1')
})

test('catalogue mutation exposes only catalogue presentation and availability fields', () => {
  const row = { version: 7, code: 'mapping.initiate', contexts: [] }
  const expected = { name: 'Mapping', active: true, assignable: true, expected_version: 7, reason: 'Restore' }
  const proposal = catalogueProposal(row, 'Mapping', true, true, ' Restore ')

  assert.deepEqual(proposal, expected)
  assert.equal(Object.hasOwn(proposal, 'requires_approval'), false)
  assert.equal(Object.hasOwn(proposal, 'independent_reviewers'), false)
})

test('access policy requests bind the exact operation and business, not the execution endpoint', () => {
  const path = accessPolicyPath('entity/a', 'direct_access')

  assert.equal(path, 'authorization/operation-policies/entity%2Fa/direct_access')
  assert.equal(policyApprovalsPath(path), `${path}/approvals`)
  assert.equal(policyDecisionPath(path, 'change/b'), `${path}/approvals/change%2Fb/decision`)
  assert.notEqual(accessPolicyPath('entity/a', 'delegate_access'), path)
})


test('operation source routes preserve the exact context and never use action routes', () => {
  const path = accessPolicyPath('business/a', 'direct_access')

  assert.equal(accessSourcesPath(path), `${path}/sources`)
  assert.deepEqual(sourceBinding('user', 'user-id', 'source-id'), { source: 'user', source_id: 'source-id', user_id: 'user-id' })
  assert.deepEqual(sourceBinding('role', 'role-id'), { source: 'role', role_id: 'role-id' })
  assert.deepEqual(sourceBinding('inherited', 'irrelevant'), { source: 'inherited' })
})


test('catalogue proposal cannot write development-defined applicability', () => {
  const row = { version: 12, code: 'mapping.initiate', contexts: [{ entity_kind: 'Shop', workspace: null }] }

  assert.deepEqual(catalogueProposal(row, 'Mapping', true, true, ' Restrict '), { name: 'Mapping', active: true, assignable: true, expected_version: 12, reason: 'Restrict' })
  assert.equal(Object.hasOwn(catalogueProposal(row, 'Mapping', true, true, ''), 'context_changes'), false)
  assert.equal(Object.hasOwn(catalogueProposal(row, 'Mapping', true, true, ''), 'contexts'), false)
})

test('subject discovery is bound to the selected operation and kind', () => {
  const path = accessPolicyPath('business/a', 'direct_access')

  assert.equal(accessSubjectsPath(path, 'role', 'Sales & service', 2), `${path}/subjects?source=role&search=Sales%20%26%20service&page=2`)
  assert.notEqual(accessSubjectsPath(path, 'user', 'AA', 1), accessSubjectsPath(path, 'role', 'AA', 1))
})

test('operation reviewer discovery binds exact operation and business', () => {
  const path = accessPolicyPath('business/id', 'account_provision')

  assert.equal(accessReviewersPath(path, 'ZZ', 2), 'authorization/operation-policies/business%2Fid/account_provision/reviewers?search=ZZ&page=2')
  assert.notEqual(accessReviewersPath(path, '', 1), catalogueReviewersPath(null, '', 1))
})


test('reviewer role discovery preserves the catalogue or exact access policy route', () => {
  const path = accessPolicyPath('entity/a', 'delegate_access')

  assert.equal(policyReviewerRolesPath(path, 'Sales & service', 2), `${path}/reviewer-roles?search=Sales%20%26%20service&page=2`)
  assert.equal(policyReviewerRolesPath(cataloguePolicyPath, '', 1), `${cataloguePolicyPath}/reviewer-roles?search=&page=1`)
  assert.notEqual(policyReviewerRolesPath(path, '', 1), accessReviewersPath(path, '', 1))
})


test('policy target discovery is operation-specific and separate from policy execution', () => {
  assert.equal(accessPolicyTargetsPath('account_provision'), 'authorization/operation-policy-targets/account_provision')
  assert.notEqual(accessPolicyTargetsPath('direct_access'), accessPolicyTargetsPath('delegate_access'))
  assert.notEqual(accessPolicyTargetsPath('direct_access'), accessPolicyPath('entity', 'direct_access'))
})


test('all availability transitions require a reason; presentation changes alone do not', () => {
  for (const active of [true, false]) {
    for (const assignable of [true, false]) {
      const row = { active, assignable }

      assert.equal(catalogueReasonRequired(row, active, assignable), false)
      assert.equal(catalogueReasonRequired(row, !active, assignable), true)
      assert.equal(catalogueReasonRequired(row, active, !assignable), true)
      assert.equal(catalogueReasonRequired(row, !active, !assignable), true)
    }
  }
})

 test('configuration approval is distinct from access action operations', async () => {
  const { policyEditorOperations, accessPolicyOperations } = await import('../src/views/apps/authorization/catalogue-contract.ts')

  assert.equal(policyEditorOperations.approval_policy_change, 'Approval policy changes')
  assert.equal(Object.hasOwn(accessPolicyOperations, 'approval_policy_change'), false)
  assert.equal(accessPolicyTargetsPath('approval_policy_change'), 'authorization/operation-policy-targets/approval_policy_change')
  assert.notEqual(accessPolicyPath('entity', 'approval_policy_change'), accessPolicyPath('entity', 'direct_access'))
})

test('notification and commercial configuration approvals use distinct typed requests', async () => {
  const { configurationOperations, configurationRequestsPath, configurationTargetsPath, configurationSubmissionResult, policyEditorOperations, accessPolicyOperations } = await import('../src/views/apps/authorization/catalogue-contract.ts')

  for (const operation of Object.keys(configurationOperations)) {
    assert.equal(policyEditorOperations[operation], configurationOperations[operation])
    assert.equal(Object.hasOwn(accessPolicyOperations, operation), false)
    assert.equal(configurationRequestsPath('entity', operation), `authorization/configuration-requests/entity/${operation}`)
    assert.equal(configurationTargetsPath(operation), `authorization/configuration-targets/${operation}`)
  }

  assert.match(configurationSubmissionResult({ status: 'pending' }), /remain in force/)
  assert.equal(configurationSubmissionResult({ version: 1 }), 'Configuration saved.')
  assert.match(configurationSubmissionResult({ status: 'approved', version: 1 }), /Unexpected response/)
  assert.match(configurationSubmissionResult({}), /Unexpected response/)
})


import { typedApprovalOperations, recoverySubmissionPath, recoverySubmissionResult, configurationRequestsPath } from '../src/views/apps/authorization/catalogue-contract.ts'

test('recovery uses exact entity routes and distinguishes pending from credential delivery', () => {
  assert.equal(typedApprovalOperations.account_recovery, 'Account recovery')
  assert.equal(recoverySubmissionPath({id: 'a/b', kind: 'Sub-Portal'}), 'providers/a%2Fb/users/recover')
  assert.equal(recoverySubmissionPath({id: 'org', kind: 'Organization', tenant_id: 't/a'}), 'tenants/t%2Fa/organization-users/recover')
  assert.equal(recoverySubmissionPath({id: 'org', kind: 'Organization'}), null)
  assert.equal(recoverySubmissionPath({id: 'portal', kind: 'Main Portal'}), null)
  assert.equal(configurationRequestsPath('a/b', 'account_recovery'), 'authorization/configuration-requests/a%2Fb/account_recovery')
  assert.match(recoverySubmissionResult({status: 'pending'}), /No credentials changed/)
  assert.match(recoverySubmissionResult({delivery: 'failed'}), /delivery failed/)
  assert.match(recoverySubmissionResult({delivery: 'sent'}), /Credentials sent/)
  assert.match(recoverySubmissionResult({status: 'pending', delivery: 'sent'}), /No credentials changed/)
  assert.match(recoverySubmissionResult({}), /Unexpected response/)
})

test('restriction, scope and clearance approval policies are distinct from executable access actions', async () => {
  const { policyEditorOperations, accessPolicyOperations } = await import('../src/views/apps/authorization/catalogue-contract.ts')

  for (const operation of ['assign', 'revoke', 'edit', 'deny_remove', 'deny_expiry', 'deny_exception', 'scope', 'user_clearance', 'role_clearance']) {
    assert.ok(Object.hasOwn(policyEditorOperations, operation))
    assert.equal(Object.hasOwn(accessPolicyOperations, operation), false)
    assert.equal(accessPolicyPath('entity', operation), `authorization/operation-policies/entity/${operation}`)
  }
})


test('role cancellation follows the backend default-policy capability and is never inferred from a source path', () => {
  const policy = { version: 1, stages: [], expiry_minutes: null }

  assert.deepEqual(policyCancellationFields(policy, true), {})
  assert.deepEqual(policyCancellationFields({ ...policy, cancel_pending_editable: false }, true), {})
  assert.deepEqual(policyCancellationFields({ ...policy, cancel_pending_editable: true }, true), { cancel_pending: true })
  assert.deepEqual(policyCancellationFields({ ...policy, cancel_pending_editable: true }, false), { cancel_pending: false })
})
