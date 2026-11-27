import test from 'node:test'
import assert from 'node:assert/strict'

import { restrictionPath, canDecideRestriction, denyAdministrationPath, denyRowPath, denyExpiryPath, denyExceptionPath, denyExceptionRowPath } from '../src/views/apps/authorization/restriction-contract.ts'

import { approvalResult as restrictionResult } from '../src/views/apps/authorization/approval-contract.ts'

test('restriction routes bind the selected entity and change', () => {
  assert.equal(restrictionPath('business-a'), 'entities/business-a/roles/restrictions/approvals')
  assert.equal(restrictionPath('business-a', 'change-b'), 'entities/business-a/roles/restrictions/approvals/change-b/decision')
})
test('only eligible reviewers in the current entity can submit', () => {
  const row = { business_id: 'a', can_decide: true }

  assert.equal(canDecideRestriction(row, 'a', false), true)
  assert.equal(canDecideRestriction(row, 'b', false), false)
  assert.equal(canDecideRestriction(row, 'a', true), false)
  assert.equal(canDecideRestriction({ ...row, can_decide: false }, 'a', false), false)
})
test('pending and unsuccessful decisions never display an applied status', () => {
  assert.match(restrictionResult('pending'), /Further approval required/)
  assert.match(restrictionResult('invalidated'), /No expansion applied/)
  assert.match(restrictionResult('expired'), /No expansion applied/)
  assert.equal(restrictionResult('rejected'), 'Request rejected.')
  assert.equal(restrictionResult('approved'), 'Request approved.')
  assert.match(restrictionResult('unknown'), /Refresh before continuing/)
})

test('AUTH-15 administration routes bind the entity and deny row', () => {
  assert.equal(denyAdministrationPath('business-a'), 'entities/business-a/roles/denies')
  assert.equal(denyRowPath('business-a', 'deny-1'), 'entities/business-a/roles/denies/deny-1')
  assert.equal(denyExpiryPath('business-a', 'deny-1'), 'entities/business-a/roles/denies/deny-1/expiry')
  assert.equal(denyExceptionPath('business-a'), 'entities/business-a/roles/denies/exceptions')
  assert.equal(denyExceptionRowPath('business-a', 'exc-1'), 'entities/business-a/roles/denies/exceptions/exc-1')
})
