// Third-party Imports
import type * as Icon from 'lucide-react'

type IconName = keyof typeof Icon

export type MenuLeafSubItem = {
  label: string
  href: string
  activePath?: string
  badge?: string
  badgeClassName?: string
  target?: '_blank' | '_self' | '_parent' | '_top'
}

export type MenuGroupSubItem = {
  label: string
  childItems: MenuLeafSubItem[]
}

export type MenuSubItem = MenuLeafSubItem | MenuGroupSubItem

export type MenuItem = {
  icon: IconName
  label: string
  /** The `workspace-access` `administration` key that gates this menu item's visibility. */
  workspace?: string
} & (
  | {
      href: string
      badge?: string
      badgeClassName?: string
      childItems?: never
      target?: '_blank' | '_self' | '_parent' | '_top'
    }
  | { href?: never; badge?: never; childItems: MenuSubItem[] }
)

export type NavItem = {
  groupLabel?: string
  items: MenuItem[]
}

/**
 * CBMS Main Portal navigation (§4.3 / M3).
 *
 * This replaces the template demo navigation. Entries carrying a `workspace` key are gated by the
 * matching `workspace-access` `administration` capability (§5) so unauthorized features are hidden;
 * visibility is presentation only and the backend still authorizes every route. Only features with
 * existing CBMS implementations are listed here (no dead links / placeholders). Capabilities whose
 * frontend surface is part of M5–M8 are intentionally omitted until those pages land.
 */
export const navItems: NavItem[] = [
  {
    groupLabel: 'Workspace',
    items: [
      {
        icon: 'LayoutDashboard',
        label: 'Dashboard',
        href: '/pages/main-portal-dashboard'
      }
    ]
  },
  {
    groupLabel: 'Access Control',
    items: [
      {
        icon: 'Users',
        label: 'Users & Roles',
        childItems: [
          { label: 'Directory', href: '/apps/users/list' },
          { label: 'Roles', href: '/apps/roles' },
          { label: 'Role Approvals', href: '/apps/role-approvals' }
        ]
      },
      {
        icon: 'ShieldAlert',
        label: 'Authorization',
        childItems: [
          { label: 'Permissions', href: '/apps/permissions' },
          { label: 'Scopes', href: '/apps/scopes' },
          { label: 'Clearances', href: '/apps/clearances' },
          { label: 'Restriction Administration', href: '/apps/restriction-administration' },
          { label: 'Restriction Approvals', href: '/apps/restriction-approvals' }
        ]
      }
    ]
  }
]

