import { render, screen, fireEvent, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { beforeEach, describe, expect, it, vi } from 'vitest'

const setTheme = vi.fn()
const updateSettings = vi.fn()
let resolvedTheme = 'light'
let settings = { mode: 'dark', layout: 'compact' }

vi.mock('next-themes', () => ({
  useTheme: () => ({ setTheme, resolvedTheme })
}))

vi.mock('@/hooks/use-settings', () => ({
  useSettings: () => ({ settings, updateSettings })
}))

import BlankLayout from './BlankLayout'
import Footer from './Footer'
import ModeToggle from './ModeToggle'
import ScrollToTop from './ScrollToTop'

describe('core layout components', () => {
  beforeEach(() => {
    setTheme.mockReset()
    updateSettings.mockReset()
    resolvedTheme = 'light'
    settings = { mode: 'dark', layout: 'compact' }
    window.scrollTo = vi.fn()
    window.scrollY = 0
  })

  it('renders children through the blank layout', () => {
    render(<BlankLayout><main>Application content</main></BlankLayout>)

    expect(screen.getByRole('main')).toHaveTextContent('Application content')
  })

  it('syncs configured mode and toggles the displayed theme', async () => {
    const user = userEvent.setup()

    render(<ModeToggle />)

    await waitFor(() => expect(setTheme).toHaveBeenCalledWith('dark'))
    await user.click(screen.getByRole('button', { name: 'Toggle theme' }))

    expect(updateSettings).toHaveBeenCalledWith({ mode: 'dark' })
    expect(setTheme).toHaveBeenLastCalledWith('dark')
  })

  it('uses resolved system theme when selecting the next mode', async () => {
    resolvedTheme = 'dark'
    settings = { mode: 'system', layout: 'full' }
    const user = userEvent.setup()

    render(<ModeToggle />)

    await user.click(screen.getByRole('button', { name: 'Toggle theme' }))

    expect(updateSettings).toHaveBeenCalledWith({ mode: 'light' })
    expect(setTheme).toHaveBeenLastCalledWith('light')
  })

  it('reveals the scroll control after scrolling and returns to the top', async () => {
    const user = userEvent.setup()

    render(<ScrollToTop />)
    const button = screen.getByRole('button', { name: 'Scroll to top' })

    expect(button).toHaveClass('scale-0')
    window.scrollY = 400
    fireEvent.scroll(window)
    expect(button).not.toHaveClass('scale-0')

    await user.click(button)
    expect(window.scrollTo).toHaveBeenCalledWith({ top: 0, behavior: 'smooth' })
  })

  it('renders all approved footer navigation destinations as external links', () => {
    render(<Footer />)

    expect(screen.getByRole('link', { name: 'shadcn/studio' })).toHaveAttribute('target', '_blank')
    expect(screen.getByRole('link', { name: 'More Dashboards' })).toHaveAttribute('target', '_blank')
    expect(screen.getByRole('link', { name: 'Support' })).toHaveAttribute('href', 'https://shadcnstudio.com/support')
  })

  it('hides the scroll control when the page returns above the threshold', () => {
    window.scrollY = 400
    render(<ScrollToTop />)
    const button = screen.getByRole('button', { name: 'Scroll to top' })

    expect(button).not.toHaveClass('scale-0')

    window.scrollY = 100
    fireEvent.scroll(window)
    expect(button).toHaveClass('scale-0')
  })

  it('renders the current year and compact footer links', () => {
    render(<Footer />)

    expect(screen.getByRole('contentinfo')).toHaveTextContent(`©${new Date().getFullYear()}`)
    expect(screen.getByRole('link', { name: 'License' })).toHaveAttribute('href', 'https://shadcnstudio.com/license')
    expect(screen.getByRole('link', { name: 'Documentation' })).toHaveAttribute(
      'href',
      'https://shadcnstudio.com/docs/documentation-admin/getting-started'
    )
  })

  it('keeps the scroll control hidden at the threshold boundary', () => {
    window.scrollY = 320
    render(<ScrollToTop />)

    expect(screen.getByRole('button', { name: 'Scroll to top' })).toHaveClass('scale-0')
  })

})

