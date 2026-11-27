import test from 'node:test'
import assert from 'node:assert/strict'

import { accessActionTargetPath, accessActionUsersPath, accessActionReviewersPath, accessActionPermissionsPath, permissionNames, accessPaths, accessDecisionPath, accessSubmissionResult, delegationListPath, delegationRevocationPath } from '../src/views/apps/authorization/access-operation-contract.ts'
import { accessPolicyPath, policyDecisionPath } from '../src/views/apps/authorization/catalogue-contract.ts'

test('customer provisioning binds its business inbox separately from its tenant writer', () => {
  const binding = { operation: 'account_provision', tenant: 'tenant/a', business: 'business/b' }

  assert.deepEqual(accessPaths(binding), { submit: 'tenants/tenant%2Fa/organization-users', inbox: 'tenants/tenant%2Fa/organization-users/provisioning-approvals/business%2Fb', current: null })
  assert.equal(accessDecisionPath(binding, 'change/c'), 'tenants/tenant%2Fa/organization-users/provisioning-approvals/business%2Fb/change%2Fc/decision')
})
test('Sub-Portal provisioning never uses a customer tenant path', () => {
  const binding = { operation: 'account_provision', tenant: null, business: 'provider/a' }

  assert.deepEqual(accessPaths(binding), { submit: 'providers/provider%2Fa/users', inbox: 'providers/provider%2Fa/users/provisioning-approvals', current: null })
  assert.equal(accessDecisionPath(binding, 'request'), 'providers/provider%2Fa/users/provisioning-approvals/request/decision')
})
test('restoration and direct access use the exact observed user and business context', () => {
  const restore = { operation: 'account_restore', tenant: 't', code: 'AA0000' }
  const access = { operation: 'direct_access', tenant: 't', business: 'b', code: 'AA0000' }

  assert.equal(accessPaths(restore).current, 'tenants/t/organization-users/AA0000/lifecycle')
  assert.equal(accessDecisionPath(restore, 'x'), 'tenants/t/organization-users/AA0000/lifecycle/approvals/x/decision')
  assert.equal(accessPaths(access).current, 'tenants/t/organization-users/AA0000/business-access/b')
  assert.equal(accessDecisionPath(access, 'x'), 'tenants/t/organization-users/AA0000/business-access/b/approvals/x/decision')
})
test('delegation and policy-change decisions cannot share an endpoint', () => {
  const binding = { operation: 'delegate_access', tenant: 't', business: 'b' }

  assert.deepEqual(accessPaths(binding), { submit: 'tenants/t/businesses/b/access-delegations', inbox: 'tenants/t/businesses/b/access-delegations/approvals', current: null })
  assert.equal(accessDecisionPath(binding, 'x'), 'tenants/t/businesses/b/access-delegations/approvals/x/decision')
  assert.notEqual(accessDecisionPath(binding, 'x'), policyDecisionPath(accessPolicyPath('b', 'delegate_access'), 'x'))
})
test('pending and unexpected responses cannot be presented as executed operations', () => {
  assert.match(accessSubmissionResult({ status: 'pending', user_code: 'AA0000' }), /No requested access changes have been applied/)
  assert.match(accessSubmissionResult({ status: 'invalidated', grant_id: 'x' }), /Unexpected/)
  assert.match(accessSubmissionResult({ status: 'approved' }), /Unexpected/)
  assert.match(accessSubmissionResult({}), /Unexpected/)
})
test('execution result distinguishes account creation from credential delivery', () => {
  assert.match(accessSubmissionResult({ status: 'approved', user_code: 'AA0000', delivery: 'failed' }), /Account created: AA0000.*Setup delivery failed/)
  assert.match(accessSubmissionResult({ user_code: 'AA0000', delivery: 'sent' }), /Setup delivery sent/)
  assert.equal(accessSubmissionResult({ status: 'approved', grant_id: 'g' }), 'Delegation created.')
  assert.equal(accessSubmissionResult({ status: 'approved', state: 'Active' }), 'Account state: Active.')
  assert.equal(accessSubmissionResult({ associated: false, in_scope: false, actions: [] }), 'Direct access updated.')
})

test('action discovery uses its own exact operation and business path', () => {
  assert.equal(accessActionTargetPath('direct_access'), 'authorization/access-action-targets/direct_access')
  assert.equal(accessActionUsersPath('delegate_access', 'b/c'), 'authorization/access-action-targets/delegate_access/b%2Fc/users')
  assert.notEqual(accessActionTargetPath('account_restore'), accessPolicyPath('b', 'account_restore'))
  assert.equal(accessActionReviewersPath('direct_access', 'b/c', 'AA0000', 'AA', 2), 'authorization/access-action-targets/direct_access/b%2Fc/reviewers?search=AA&page=2&code=AA0000')
  assert.equal(accessActionReviewersPath('account_provision', 'b', null, '', 1), 'authorization/access-action-targets/account_provision/b/reviewers?search=&page=1')
})

test('delegation management uses an exact target list and the existing grant revoke writer', () => {
  const binding = { operation: 'delegate_access', tenant: 't/a', business: 'b/c' }

  assert.equal(delegationListPath(binding, 2), 'tenants/t%2Fa/businesses/b%2Fc/access-delegations?page=2')
  assert.equal(delegationRevocationPath('g/x'), 'organization-access-delegations/g%2Fx/revoke')
  assert.equal(accessSubmissionResult({ status: 'revoked' }), 'Delegation revoked.')
})

test('access permission discovery binds the exact operation and business; labels never expose technical codes', () => {
  assert.equal(accessActionPermissionsPath({ operation: 'direct_access', tenant: 't', business: 'b/c', code: 'AA0000' }), 'authorization/access-action-targets/direct_access/b%2Fc/permissions')
  assert.equal(accessActionPermissionsPath({ operation: 'account_restore', tenant: 't', code: 'AA0000' }), null)
  assert.equal(permissionNames(['user.create', 'unknown.code'], { 'user.create': 'Add User' }), 'Add User, Unavailable permission')
  assert.equal(permissionNames([], {}), 'None')
})


test('permission presentation never renders missing, empty or inherited property names', () => {
  const labels = Object.assign(Object.create({ 'mapping.confirm': 'Inherited label' }), { 'mapping.initiate': 'Start Business Mapping', 'mapping.end': '  ', 'mapping.reject': null })

  assert.equal(permissionNames(['mapping.initiate', 'mapping.confirm', 'mapping.end', 'constructor', '__proto__', 'mapping.reject'], labels), 'Start Business Mapping, Unavailable permission, Unavailable permission, Unavailable permission, Unavailable permission, Unavailable permission')
  assert.equal(permissionNames(['mapping.initiate']), 'Unavailable permission')
  assert.equal(permissionNames(['mapping.initiate'], { 'mapping.initiate': 'Renamed Permission' }), 'Renamed Permission')
})


test('provider restoration uses the exact provider account lifecycle endpoints', () => {
  const binding = { operation: 'account_restore', tenant: null, business: 'provider', code: 'AA0000' }

  assert.deepEqual(accessPaths(binding), { submit: 'providers/provider/users/AA0000/lifecycle', current: 'providers/provider/users/AA0000/lifecycle', inbox: 'providers/provider/users/AA0000/lifecycle/approvals' })
  assert.equal(accessDecisionPath(binding, 'request'), 'providers/provider/users/AA0000/lifecycle/approvals/request/decision')
})
