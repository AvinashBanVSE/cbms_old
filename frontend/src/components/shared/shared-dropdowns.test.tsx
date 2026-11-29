import { render, screen, fireEvent } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { describe, expect, it, vi } from 'vitest'

import ActivityDialog from './ActivityDialog'
import NotificationDropdown from './NotificationDropdown'
import ProfileDropdown from './ProfileDropdown'

const trigger = (label: string) => <button type='button'>{label}</button>

const push = vi.fn()

vi.mock('next/navigation', () => ({
  useRouter: () => ({ push, replace: vi.fn() })
}))

vi.mock('@/contexts/sessionContext', () => ({
  useSession: () => ({
    context: { identity: { code: 'AA0001', email: 'owner@example.test' } },
    logout: vi.fn()
  })
}))

describe('shared header dropdowns', () => {
  it('opens the activity sheet with recent activity', () => {
    render(<ActivityDialog trigger={trigger('Activity')} defaultOpen />)

    expect(screen.getByRole('heading', { name: 'Activity' })).toBeInTheDocument()
    expect(screen.getByText('Joe Lincoln')).toBeInTheDocument()
    expect(screen.getByText('invoices.pdf')).toBeInTheDocument()
  })

  it('switches notification tabs and displays the selected category', async () => {
    const user = userEvent.setup()

    render(<NotificationDropdown trigger={trigger('Notifications')} defaultOpen />)

    expect(screen.getByText('Mark Bush')).toBeInTheDocument()
    await user.click(screen.getByRole('tab', { name: 'General' }))

    expect(screen.getByText('Fred Campbell')).toBeInTheDocument()
    expect(screen.queryByText('Mark Bush')).not.toBeInTheDocument()
  })

  it('opens the profile menu with account navigation', () => {
    render(<ProfileDropdown />)
    const button = screen.getByRole('button')

    fireEvent.pointerDown(button)
    fireEvent.click(button)

    expect(button).toHaveAttribute('aria-expanded', 'true')
    expect(screen.getByText('AA0001')).toBeInTheDocument()
    expect(screen.getByText('My Profile')).toBeInTheDocument()
    expect(screen.getByText('Account Security')).toBeInTheDocument()
    expect(screen.getByText('Sign out')).toBeInTheDocument()
  })
})
