import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { beforeEach, describe, expect, it, vi } from 'vitest'

import SidebarLayout from './Sidebar'
import { SidebarProvider } from '@/components/ui/sidebar'

const pathname = vi.fn()
const searchParams = vi.fn()

vi.mock('next/navigation', () => ({
  usePathname: () => pathname(),
  useSearchParams: () => searchParams()
}))

vi.stubGlobal('matchMedia', (query: string) => ({
  matches: false,
  media: query,
  onchange: null,
  addListener: vi.fn(),
  removeListener: vi.fn(),
  addEventListener: vi.fn(),
  removeEventListener: vi.fn(),
  dispatchEvent: vi.fn()
}))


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



Object.defineProperty(window, 'innerWidth', { writable: true, value: 1400 })

vi.mock('@/hooks/use-settings', () => ({
  useSettings: () => ({
    settings: {
      sidebarOpen: true,
      collapsible: 'icon',
      variant: 'default'
    }
  })
}))

describe('SidebarLayout', () => {
  beforeEach(() => {
    pathname.mockReturnValue('/apps/users/view/user-456')
    searchParams.mockReturnValue(new URLSearchParams())
  })

  it('renders nested navigation and marks activePath matches active', async () => {
    const user = userEvent.setup()

    render(
      <SidebarProvider>
        <SidebarLayout />
      </SidebarProvider>
    )

    expect(screen.getByText('Users')).toBeInTheDocument()
    await user.click(screen.getByText('Users'))
    expect(screen.getByRole('link', { name: 'View' })).toHaveAttribute('href', '/apps/users/view/user-001')
    expect(screen.getByRole('link', { name: 'View' })).toHaveAttribute('data-active', '')
  })

  it('marks query-string navigation active only when the query matches', async () => {
    const user = userEvent.setup()

    pathname.mockReturnValue('/pages/user-settings')
    searchParams.mockReturnValue(new URLSearchParams('setting=security'))
    render(
      <SidebarProvider>
        <SidebarLayout />
      </SidebarProvider>
    )

    await user.click(screen.getByText('User Settings'))
    expect(screen.getByRole('link', { name: 'Security' })).toHaveAttribute('data-active', '')
    expect(screen.getByRole('link', { name: 'General' })).not.toHaveAttribute('data-active', '')
  })

  it('marks external navigation links for a new tab', () => {
    render(
      <SidebarProvider>
        <SidebarLayout />
      </SidebarProvider>
    )

    expect(screen.getByRole('link', { name: 'PropXYZ' })).toHaveAttribute('target', '_blank')
    expect(screen.getByRole('link', { name: 'PropXYZ' })).toHaveAttribute(
      'href',
      'https://shadcn-nextjs-propxyz-admin-template.vercel.app/'
    )
  })
})
