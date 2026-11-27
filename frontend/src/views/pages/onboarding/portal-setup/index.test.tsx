import { render, screen } from '@testing-library/react'

import userEvent from '@testing-library/user-event'
import { beforeEach, describe, expect, it, vi } from 'vitest'

import PortalSetup from './index'

function mockJson(body: unknown, status = 200) {
  return { ok: status >= 200 && status < 300, status, json: vi.fn().mockResolvedValue(body) }
}

// Completes the portal step with names and a valid deployment secret.
async function fillPortalStep(secret = 'auth25-e2e-secret-0123456789-abcdef') {
  await userEvent.type(screen.getByLabelText('Legal Name'), 'Auth25 Legal')
  await userEvent.type(screen.getByLabelText('Professional Name'), 'Auth25 Professional')
  await userEvent.type(screen.getByLabelText('Deployment Secret'), secret)
  await userEvent.click(screen.getByRole('button', { name: 'Continue to Owner Setup' }))
}

describe('PortalSetup', () => {
  beforeEach(() => { vi.restoreAllMocks() })

  // Waits for the installation-status probe to settle before driving the wizard.
  async function settleForm() {
    await screen.findByLabelText('Legal Name')
  }

  it('rejects an invalid deployment secret and keeps the portal step', async () => {
    vi.stubGlobal('fetch', vi.fn(url => {
      if (url.endsWith('/api/v1/installation')) return Promise.resolve(mockJson({ stage: 'setup_required' }))
      if (url.endsWith('/api/v1/csrf')) return Promise.resolve(mockJson({ token: 'csrf-1' }))

      return Promise.resolve(mockJson({ message: 'The deployment secret is invalid or setup is not authorized.' }, 403))
    }))

    render(<PortalSetup />)
    await settleForm()
    await fillPortalStep('short-secret')

    expect(await screen.findByRole('alert')).toHaveTextContent('The deployment secret is invalid or setup is not authorized.')

    // Setup replay is refused: no owner fields are offered yet.
    expect(screen.queryByLabelText('Owner Name')).not.toBeInTheDocument()
  })

  it('configures the portal then captures the returned owner user code', async () => {
    const fetchSpy = vi.fn(url => {
      if (url.endsWith('/api/v1/installation')) return Promise.resolve(mockJson({ stage: 'setup_required' }))
      if (url.endsWith('/api/v1/csrf')) return Promise.resolve(mockJson({ token: 'csrf-token-1' }))
      if (url.endsWith('/api/v1/installation/owner')) return Promise.resolve(mockJson({ stage: 'ready', user_code: 'AA0001' }))

      return Promise.resolve(mockJson({ stage: 'owner_required' }, 200))
    })

    vi.stubGlobal('fetch', fetchSpy)

    render(<PortalSetup />)
    await settleForm()
    await fillPortalStep()
    expect(await screen.findByLabelText('Owner Name')).toBeInTheDocument()

    // The setup submission carries the deployment secret and trimmed names.
    expect(fetchSpy).toHaveBeenCalledWith('/api/v1/installation/setup', expect.objectContaining({
      headers: expect.objectContaining({ 'X-CSRF-TOKEN': 'csrf-token-1', 'X-Setup-Code': 'auth25-e2e-secret-0123456789-abcdef' }),
      body: JSON.stringify({ legal_name: 'Auth25 Legal', professional_name: 'Auth25 Professional' }),
    }))

    await userEvent.type(screen.getByLabelText('Owner Name'), 'Auth25 Owner')
    await userEvent.type(screen.getByLabelText('Email'), 'owner@auth25.test')
    await userEvent.type(screen.getByLabelText('Permanent Password'), 'Auth25-Permanent-879!')
    await userEvent.type(screen.getByLabelText('Deployment Secret'), 'auth25-e2e-secret-0123456789-abcdef')
    await userEvent.click(screen.getByRole('button', { name: 'Create Portal Owner' }))

    expect(await screen.findByText('Main Portal setup completed')).toBeInTheDocument()
    expect(screen.getByText('AA0001')).toBeInTheDocument()
  })

  it('rejects owner setup replay and reports the returned conflict detail', async () => {
    vi.stubGlobal('fetch', vi.fn(url => {
      if (url.endsWith('/api/v1/installation')) return Promise.resolve(mockJson({ stage: 'owner_required' }))
      if (url.endsWith('/api/v1/csrf')) return Promise.resolve(mockJson({ token: 'csrf-token-1' }))

      return Promise.resolve(mockJson({ message: 'Setup already completed.' }, 409))
    }))

    render(<PortalSetup />)
    await screen.findByLabelText('Owner Name')
    await userEvent.type(screen.getByLabelText('Owner Name'), 'Auth25 Owner')
    await userEvent.type(screen.getByLabelText('Email'), 'owner@auth25.test')
    await userEvent.type(screen.getByLabelText('Permanent Password'), 'Auth25-Permanent-879!')
    await userEvent.type(screen.getByLabelText('Deployment Secret'), 'auth25-e2e-secret-0123456789-abcdef')
    await userEvent.click(screen.getByRole('button', { name: 'Create Portal Owner' }))

    expect(await screen.findByRole('alert')).toHaveTextContent('The setup stage has changed. Refresh to continue from the current stage.')
    expect(screen.queryByText('Main Portal setup completed')).not.toBeInTheDocument()
  })

  it('reports a short permanent password through validation detail', async () => {
    vi.stubGlobal('fetch', vi.fn(url => {
      if (url.endsWith('/api/v1/installation')) return Promise.resolve(mockJson({ stage: 'owner_required' }))
      if (url.endsWith('/api/v1/csrf')) return Promise.resolve(mockJson({ token: 'csrf-token-1' }))

      return Promise.resolve(mockJson({ errors: { password: ['The permanent password must be at least 15 characters.'] } }, 422))
    }))

    render(<PortalSetup />)
    await screen.findByLabelText('Owner Name')
    await userEvent.type(screen.getByLabelText('Owner Name'), 'Auth25 Owner')
    await userEvent.type(screen.getByLabelText('Email'), 'owner@auth25.test')
    await userEvent.type(screen.getByLabelText('Permanent Password'), 'Auth25-Permanent-879!')
    await userEvent.type(screen.getByLabelText('Deployment Secret'), 'auth25-e2e-secret-0123456789-abcdef')
    await userEvent.click(screen.getByRole('button', { name: 'Create Portal Owner' }))

    expect(await screen.findByRole('alert')).toHaveTextContent('The permanent password must be at least 15 characters.')
  })

  it('reports an unexpected installation stage without offering setup', async () => {
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(mockJson({ stage: 'unexpected' })))

    render(<PortalSetup />)
    expect(await screen.findByRole('alert')).toHaveTextContent('Unexpected installation stage.')

    // The wizard never advances past the portal step, so no owner step is offered.
    expect(screen.queryByLabelText('Owner Name')).not.toBeInTheDocument()
  })

  it('continues to sign-in when installation is already ready', async () => {
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(mockJson({ stage: 'ready' })))

    render(<PortalSetup />)
    expect(await screen.findByText('Main Portal setup completed')).toBeInTheDocument()
    expect(screen.getByText(/Setup is already complete/)).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Continue to Sign In' })).toBeInTheDocument()
  })
})
