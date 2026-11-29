'use client'

// React Imports
import { useCallback, useEffect, useMemo, useState } from 'react'

// Next Imports
import { useRouter } from 'next/navigation'

// Third-party Imports
import { SearchIcon } from 'lucide-react'

// Component Imports
import { Button } from '@/components/ui/button'
import {
  Command,
  CommandDialog,
  CommandEmpty,
  CommandGroup,
  CommandInput,
  CommandItem,
  CommandList
} from '@/components/ui/command'
import { Kbd } from '@/components/ui/kbd'

// Config Imports
import { navItems } from '@/configs/navConfig'
import { useSession } from '@/contexts/sessionContext'
import type { MenuGroupSubItem, MenuSubItem } from '@/configs/navConfig'

type CommandItem = { label: string; href: string; workspace?: string }

const isGroup = (item: MenuSubItem): item is MenuGroupSubItem => 'childItems' in item

const CommandMenu = () => {
  // States
  const [open, setOpen] = useState(false)
  const [search, setSearch] = useState('')

  // Hooks
  const router = useRouter()
  const { hasAdministration } = useSession()

  const commandItems = useMemo<CommandItem[]>(() => navItems.flatMap(group => group.items.flatMap(item => {
    if (item.workspace && !hasAdministration(item.workspace)) return []
    if (!item.childItems) return [{ label: item.label, href: item.href }]

    const firstDestination = item.childItems.find((subItem): subItem is Exclude<MenuSubItem, MenuGroupSubItem> => !isGroup(subItem))

    return [{ label: item.label, href: firstDestination?.href ?? '#' }, ...item.childItems.flatMap((subItem): CommandItem[] => {
      if (isGroup(subItem)) return subItem.childItems.map(leaf => ({ label: `${item.label} · ${leaf.label}`, href: leaf.href, workspace: leaf.workspace }))

      return [{ label: `${item.label} · ${subItem.label}`, href: subItem.href, workspace: subItem.workspace }]
    }).filter(entry => !entry.workspace || hasAdministration(entry.workspace))]
  })), [hasAdministration])

  const runCommand = useCallback((command: () => unknown) => {
    setOpen(false)
    command()
  }, [])

  useEffect(() => {
    const down = (e: KeyboardEvent) => {
      if ((e.key === 'k' && (e.metaKey || e.ctrlKey)) || e.key === '/') {
        if (
          (e.target instanceof HTMLElement && e.target.isContentEditable) ||
          e.target instanceof HTMLInputElement ||
          e.target instanceof HTMLTextAreaElement ||
          e.target instanceof HTMLSelectElement
        ) {
          return
        }

        e.preventDefault()
        setOpen(open => !open)
      }
    }

    document.addEventListener('keydown', down)

    return () => document.removeEventListener('keydown', down)
  }, [])

  return (
    <>
      <Button
        variant='ghost'
        className='hidden px-2.5 font-normal hover:bg-transparent sm:block dark:hover:bg-transparent'
        onClick={() => setOpen(true)}
      >
        <div className='text-muted-foreground hidden items-center gap-1.5 text-sm sm:flex'>
          <SearchIcon />
          <span>Type to search...</span>
          <Kbd>⌘K</Kbd>
        </div>
      </Button>
      <Button variant='ghost' size='icon' className='sm:hidden' onClick={() => setOpen(true)}>
        <SearchIcon />
        <span className='sr-only'>Search</span>
      </Button>
      <CommandDialog open={open} onOpenChange={setOpen}>
        <Command
          className='**[[cmdk-group-heading]]:text-muted-foreground **:data-[slot=command-input-wrapper]:h-10 [&_[cmdk-item]_svg]:h-5 [&_[cmdk-item]_svg]:w-5 **:[[cmdk-group-heading]]:px-2 **:[[cmdk-group-heading]]:font-medium **:[[cmdk-group]]:px-2 **:[[cmdk-group]:not([hidden])_~[cmdk-group]]:pt-0 **:[[cmdk-input-wrapper]_svg]:h-5 **:[[cmdk-input-wrapper]_svg]:w-5 **:[[cmdk-input]]:h-12 **:[[cmdk-item]]:px-2 **:[[cmdk-item]]:py-3'
          filter={(value, search, keywords) => {
            search = search.toLowerCase()
            value = value.toLowerCase()

            // Exact match with item name (highest priority)
            if (value === search) return 2

            // Partial match with item name (medium priority)
            if (value.includes(search)) return 1.5

            // Match in tags/keywords (lowest priority)
            if (keywords && keywords.length > 0) {
              // Check for exact tag match first
              if (keywords.some(keyword => keyword.toLowerCase() === search)) return 1.25

              // Then check for partial matches in tags
              const extendedValue = value + ' ' + keywords.join(' ').toLowerCase()

              if (extendedValue.includes(search)) return 1
            }

            return 0
          }}
        >
          <CommandInput placeholder='Type a command or search...' value={search} onValueChange={setSearch} />
          <CommandList>
            <CommandEmpty>No results found.</CommandEmpty>
            <CommandGroup heading='Authorized CBMS destinations'>
              {commandItems.map(item => (
                <CommandItem value={item.label} key={item.href + item.label} onSelect={() => runCommand(() => router.push(item.href))}>
                  <SearchIcon />
                  <span>{item.label}</span>
                </CommandItem>
              ))}
            </CommandGroup>
          </CommandList>
        </Command>
      </CommandDialog>
    </>
  )
}

export default CommandMenu
