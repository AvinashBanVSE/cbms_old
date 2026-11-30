import { render, screen } from '@testing-library/react'

import userEvent from '@testing-library/user-event'
import { beforeEach, describe, expect, it, vi } from 'vitest'

import AccountSetup from './index'

function response(body: unknown, status = 200) {
  return { ok: status >= 200 && status < 300, status, json: vi.fn().mockResolvedValue(body) }
}

describe('AccountSetup', () => {
  beforeEach(() => { vi.restoreAllMocks() })

  it('verifies the setup proof through the shared CSRF-backed endpoint', async () => {
    const fetchSpy = vi.fn((url: string) => {
      if (url.endsWith('/api/v1/csrf')) return Promise.resolve(response({ token: 'csrf-token' }))

      return Promise.resolve(response({ stage: 'set_password' }))
    })

    vi.stubGlobal('fetch', fetchSpy)
    render(<AccountSetup />)

    await userEvent.type(screen.getByLabelText('User Code'), 'ao5123')
    await userEvent.type(screen.getByLabelText('Temporary Password'), 'a'.repeat(32))
    await userEvent.click(screen.getByRole('button', { name: 'Verify credentials' }))

    expect(await screen.findByText('Credential verified. Choose your permanent password.')).toBeInTheDocument()
    expect(fetchSpy).toHaveBeenCalledWith('/api/v1/organization-setup/verify', expect.objectContaining({
      credentials: 'include',
      headers: expect.objectContaining({ 'X-CSRF-TOKEN': 'csrf-token' }),
      body: JSON.stringify({ code: 'AO5123', temporary_password: 'a'.repeat(32) })
    }))
  })

  it('completes the permanent password through the same setup session', async () => {
    const fetchSpy = vi.fn((url: string) => {
      if (url.endsWith('/api/v1/csrf')) return Promise.resolve(response({ token: 'csrf-token' }))
      if (url.endsWith('/api/v1/organization-setup/verify')) return Promise.resolve(response({ stage: 'set_password' }))

      return Promise.resolve(response({ stage: 'ready' }))
    })

    vi.stubGlobal('fetch', fetchSpy)
    render(<AccountSetup />)
    await userEvent.type(screen.getByLabelText('User Code'), 'AO5123')
    await userEvent.type(screen.getByLabelText('Temporary Password'), 'a'.repeat(32))
    await userEvent.click(screen.getByRole('button', { name: 'Verify credentials' }))
    await userEvent.type(await screen.findByLabelText('Permanent Password'), 'MangoRiver!2026#Secure')
    await userEvent.type(screen.getByLabelText('Confirm Password'), 'MangoRiver!2026#Secure')
    await userEvent.click(screen.getByRole('button', { name: 'Set permanent password' }))

    expect(await screen.findByText('Account established. You can now sign in.')).toBeInTheDocument()
    expect(fetchSpy).toHaveBeenCalledWith('/api/v1/organization-setup/complete', expect.objectContaining({
      credentials: 'include',
      body: JSON.stringify({ password: 'MangoRiver!2026#Secure', password_confirmation: 'MangoRiver!2026#Secure' })
    }))
  })

  it('surfaces single-use or context errors without advancing the setup stage', async () => {
    vi.stubGlobal('fetch', vi.fn((url: string) => {
      if (url.endsWith('/api/v1/csrf')) return Promise.resolve(response({ token: 'csrf-token' }))

      return Promise.resolve(response({ message: 'The setup proof is no longer valid.' }, 422))
    }))
    render(<AccountSetup />)
    await userEvent.type(screen.getByLabelText('User Code'), 'AO5123')
    await userEvent.type(screen.getByLabelText('Temporary Password'), 'a'.repeat(32))
    await userEvent.click(screen.getByRole('button', { name: 'Verify credentials' }))

    expect(await screen.findByRole('alert')).toHaveTextContent('The setup proof is no longer valid.')
    expect(screen.getByLabelText('User Code')).toBeInTheDocument()
    expect(screen.queryByLabelText('Permanent Password')).not.toBeInTheDocument()
  })
})
