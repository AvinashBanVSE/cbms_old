import test from 'node:test'
import assert from 'node:assert/strict'

import { clearanceBusinessesPath, clearancePath, clearanceListPath, clearanceProposal, clearanceRevokePath, scopeProposal, accessChangeResult } from '../src/views/apps/authorization/scope-clearance-contract.ts'

test('clearance routes bind the exact source and entity', () => {
  assert.equal(clearanceBusinessesPath('user'), 'authorization/clearance-businesses?source=user')
  assert.equal(clearanceBusinessesPath('role'), 'authorization/clearance-businesses?source=role')
  assert.equal(clearancePath('a/b', 'user'), 'entities/a%2Fb/clearances')
  assert.equal(clearancePath('a/b', 'role'), 'entities/a%2Fb/clearances/role')
  assert.equal(clearanceListPath('a/b', 'role', 'candidates', 2, 'Role A'), 'entities/a%2Fb/clearances/candidates?source=role&page=2&search=Role%20A')
  assert.equal(clearanceListPath('a/b', 'user', 'grants', 1), 'entities/a%2Fb/clearances/grants?source=user&page=1&search=')
  assert.equal(clearanceRevokePath('a/b', 'role', 'g/h'), 'entities/a%2Fb/clearances/role/g%2Fh')
})
test('clearance request payload never nominates reviewers or mixes target types', () => {
  assert.deepEqual(clearanceProposal('role', 'r', ' Reason '), { role_id: 'r', reason: 'Reason' })
  assert.deepEqual(clearanceProposal('user', 'u', ' Reason '), { user_id: 'u', reason: 'Reason' })
})
test('scope payload binds current version and only applicable selectors', () => {
  const profile = { selector: 'selected', version: 3, anchor_id: 'a', targets: ['b'], exclusions: ['c'], kinds: ['Shop'] }

  assert.deepEqual(scopeProposal(profile, ' Why '), { selector: 'selected', targets: ['b'], exclusions: ['c'], kinds: [], expected_version: 3, reason: 'Why' })
  assert.deepEqual(scopeProposal({...profile, selector: 'future'}, ' Why '), { selector: 'future', targets: [], exclusions: ['c'], kinds: ['Shop'], expected_version: 3, reason: 'Why' })
  for (const selector of ['self', 'snapshot']) assert.deepEqual(scopeProposal({...profile, selector}, 'Why'), { selector, targets: [], exclusions: ['c'], kinds: [], expected_version: 3, reason: 'Why' })
})
test('pending requests do not claim executed changes', () => {
  assert.match(accessChangeResult('pending'), /No change applied yet/)
  assert.equal(accessChangeResult('executed'), 'Change applied.')
  assert.match(accessChangeResult('unknown'), /Unexpected status/)
})
