import test from 'node:test'
import assert from 'node:assert/strict'

import { splitCodes } from '../src/views/apps/authorization/client-contract.ts'

test('reviewer codes are uppercased, trimmed of separators and de-duplicated', () => {
  assert.deepEqual(splitCodes('ab0001, cd0002'), ['AB0001', 'CD0002'])
  assert.deepEqual(splitCodes('ab0001 ab0001,  cd0002'), ['AB0001', 'CD0002'])
  assert.deepEqual(splitCodes('  ab0001 '), ['AB0001'])
})

test('empty and separator-only input yield no candidates', () => {
  assert.deepEqual(splitCodes(''), [])
  assert.deepEqual(splitCodes(' ,  '), [])
})
