import { render, screen, fireEvent } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { describe, expect, it } from 'vitest'

import ActivityDialog from './ActivityDialog'
import NotificationDropdown from './NotificationDropdown'
import ProfileDropdown from './ProfileDropdown'

const trigger = (label: string) => <button type='button'>{label}</button>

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
    expect(screen.getByText('John Doe')).toBeInTheDocument()
    expect(screen.getByRole('link', { name: 'My Account' })).toHaveAttribute(
      'href',
      '/pages/user-profile?view=profile'
    )
    expect(screen.getByRole('link', { name: 'Settings' })).toHaveAttribute('href', '/pages/user-settings?setting=general')
    expect(screen.getByText('Sign out').closest('a')).toHaveAttribute('href', '/pages/auth/login-v3')
  })
})
