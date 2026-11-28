import { render, screen, fireEvent } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { beforeEach, describe, expect, it, vi } from 'vitest'

import CommandMenu from './CommandMenu'

const push = vi.fn()

class ResizeObserverStub {
  observe() {}
  unobserve() {}
  disconnect() {}
}

vi.stubGlobal('ResizeObserver', ResizeObserverStub)



Element.prototype.scrollIntoView = vi.fn()

vi.mock('next/navigation', () => ({
  useRouter: () => ({ push })
}))

describe('CommandMenu', () => {
  beforeEach(() => {
    push.mockReset()
  })

  it('opens from the search button and shows suggestions', async () => {
    const user = userEvent.setup()

    render(<CommandMenu />)

    await user.click(screen.getByRole('button', { name: 'Search' }))

    expect(screen.getByRole('dialog')).toBeInTheDocument()
    expect(screen.getByText('Mail - App')).toBeInTheDocument()
    expect(screen.getByText('Pricing - Page')).toBeInTheDocument()
  })

  it('routes a selected suggestion and closes the palette', async () => {
    const user = userEvent.setup()

    render(<CommandMenu />)
    await user.click(screen.getByRole('button', { name: 'Search' }))
    await user.click(screen.getByText('Contact - App'))

    expect(push).toHaveBeenCalledWith('/apps/contact')
    expect(screen.queryByRole('dialog')).not.toBeInTheDocument()
  })

  it('filters search data and routes matching results', async () => {
    const user = userEvent.setup()

    render(<CommandMenu />)
    await user.click(screen.getByRole('button', { name: 'Search' }))
    await user.type(screen.getByPlaceholderText('Type a command or search...'), 'finance')

    expect(screen.getByText('Finance Dashboard')).toBeInTheDocument()
    expect(screen.queryByText('Mail - App')).not.toBeInTheDocument()
    await user.click(screen.getByText('Finance Dashboard'))

    expect(push).toHaveBeenCalledWith('/dashboard/finance')
  })

  it('toggles with the keyboard shortcut outside editable controls', () => {
    render(<CommandMenu />)

    fireEvent.keyDown(document, { key: 'k', ctrlKey: true })
    expect(screen.getByRole('dialog')).toBeInTheDocument()
    fireEvent.keyDown(document, { key: 'k', ctrlKey: true })
    expect(screen.queryByRole('dialog')).not.toBeInTheDocument()
  })

  it('does not intercept shortcuts from an input', () => {
    render(<CommandMenu />)
    const input = document.createElement('input')

    document.body.appendChild(input)
    input.focus()
    fireEvent.keyDown(input, { key: 'k', ctrlKey: true })

    expect(screen.queryByRole('dialog')).not.toBeInTheDocument()
    input.remove()
  })
})
