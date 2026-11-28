import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { beforeEach, describe, expect, it, vi } from 'vitest'

import Header from './Header'
import { SidebarProvider } from '@/components/ui/sidebar'

const updateSettings = vi.fn()
let settings = { layout: 'compact', sidebarOpen: true }

vi.mock('@/hooks/use-settings', () => ({
  useSettings: () => ({ settings, updateSettings })
}))

vi.mock('./CommandMenu', () => ({ default: () => <span>Command menu</span> }))
vi.mock('./ModeToggle', () => ({ default: () => <span>Mode toggle</span> }))
vi.mock('./ThemeCustomizer', () => ({ default: () => <span>Theme customizer</span> }))
vi.mock('@/components/shared/ActivityDialog', () => ({ default: () => <span>Activity</span> }))
vi.mock('@/components/shared/NotificationDropdown', () => ({ default: () => <span>Notifications</span> }))
vi.mock('@/components/shared/ProfileDropdown', () => ({ default: () => <span>Profile</span> }))

Object.defineProperty(window, 'innerWidth', { writable: true, value: 1400 })
Object.defineProperty(window, 'matchMedia', {
  writable: true,
  value: (query: string) => ({
    matches: false,
    media: query,
    onchange: null,
    addListener: vi.fn(),
    removeListener: vi.fn(),
    addEventListener: vi.fn(),
    removeEventListener: vi.fn(),
    dispatchEvent: vi.fn()
  })
})

describe('Header', () => {
  beforeEach(() => {
    updateSettings.mockReset()
    settings = { layout: 'compact', sidebarOpen: true }
  })

  it('renders the header controls and compact width class', () => {
    render(
      <SidebarProvider open={true}>
        <Header />
      </SidebarProvider>
    )

    expect(screen.getByRole('banner')).toBeInTheDocument()
    expect(screen.getByText('Command menu')).toBeInTheDocument()
    expect(screen.getByText('Profile')).toBeInTheDocument()
    expect(screen.getByRole('banner').querySelector('.max-w-348')).toBeInTheDocument()
  })

  it('updates the persisted sidebar setting when the trigger toggles', async () => {
    const user = userEvent.setup()

    render(
      <SidebarProvider open={true}>
        <Header />
      </SidebarProvider>
    )

    await user.click(screen.getByRole('button', { name: /sidebar/i }))

    expect(updateSettings).toHaveBeenCalledWith({ sidebarOpen: false })
  })

  it('uses full width for the non-compact layout', () => {
    settings = { layout: 'full', sidebarOpen: false }
    render(
      <SidebarProvider open={false}>
        <Header />
      </SidebarProvider>
    )

    expect(screen.getByRole('banner').querySelector('.w-full')).toBeInTheDocument()
    expect(screen.getByRole('banner').querySelector('.max-w-348')).not.toBeInTheDocument()
  })
})
