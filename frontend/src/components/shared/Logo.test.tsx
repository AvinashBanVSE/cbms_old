import { render, screen } from '@testing-library/react'
import { describe, expect, it } from 'vitest'

import Logo from './Logo'

describe('Logo', () => {
  it('renders the configured template name and accepts custom classes', () => {
    const { container } = render(<Logo className='custom-logo' />)

    expect(screen.getByText('AdminCN')).toBeInTheDocument()
    expect(container.firstElementChild).toHaveClass('custom-logo')
  })
})
