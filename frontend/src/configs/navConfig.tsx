// Third-party Imports
import type * as Icon from 'lucide-react'

type IconName = keyof typeof Icon

export type MenuLeafSubItem = {
  label: string
  href: string
  activePath?: string
  workspace?: string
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
 * Provisional Main Portal navigation organized by responsibility, not controllers.
 * Leaf workspace gates are presentation only; protected routes still authorize on the backend.
 */
export const navItems: NavItem[] = [
  { groupLabel: 'Dashboard', items: [{ icon: 'LayoutDashboard', label: 'Main Portal Dashboard', href: '/pages/main-portal-dashboard' }] },
  {
    groupLabel: 'Business Management',
    items: [{ icon: 'Building2', label: 'Business Entities', workspace: 'businesses', childItems: [
      { label: 'All Business Structure', href: '/apps/business-structure', workspace: 'businesses' },
      { label: 'Sub-Portals', href: '/apps/sub-portals', workspace: 'businesses' },
      { label: 'Organizations', href: '/apps/organizations', workspace: 'businesses' },
      { label: 'Distributors', href: '/apps/distributors', workspace: 'businesses' },
      { label: 'Shops', href: '/apps/shops', workspace: 'businesses' },
      { label: 'Business Identity Verification', href: '/apps/identity-verification', workspace: 'identities' }
    ] }]
  },
  {
    groupLabel: 'Service Management',
    items: [{ icon: 'ServerCog', label: 'Services', workspace: 'services', childItems: [
      { label: 'Service Catalogue', href: '/apps/service-catalogue', workspace: 'services' },
      { label: 'Module Availability', href: '/apps/module-availability', workspace: 'commercial' }
    ] }]
  },
  {
    groupLabel: 'User Management',
    items: [{ icon: 'UsersRound', label: 'Users', workspace: 'users', childItems: [
      { label: 'Main Portal User Directory', href: '/apps/users/list', workspace: 'users' },
      { label: 'Provider Users', href: '/apps/provider-users', workspace: 'provider_users' },
      { label: 'Notification Settings', href: '/apps/notification-settings', workspace: 'users' },
      { label: 'Account Security', href: '/pages/user-settings?setting=security' }
    ] }]
  },
  {
    groupLabel: 'Roles & Permissions',
    items: [{ icon: 'ShieldCheck', label: 'Authorization', workspace: 'users', childItems: [
      { label: 'Entity Roles', href: '/apps/roles', workspace: 'users' },
      { label: 'Permission Catalogue', href: '/apps/permissions', workspace: 'users' },
      { label: 'Delegated Access', href: '/apps/access-operations', workspace: 'users' },
      { label: 'Scope Administration', href: '/apps/scopes', workspace: 'users' },
      { label: 'Data Clearances', href: '/apps/clearances', workspace: 'users' },
      { label: 'Restrictions and Direct Deny', href: '/apps/restriction-administration', workspace: 'users' }
    ] }]
  },
  {
    groupLabel: 'Commercial Management',
    items: [{ icon: 'BadgeDollarSign', label: 'Commercial', workspace: 'commercial', childItems: [
      { label: 'Accounts, Plans and Subscriptions', href: '/apps/commercial', workspace: 'commercial' }
    ] }]
  },
  {
    groupLabel: 'Approvals',
    items: [{ icon: 'ClipboardCheck', label: 'Approval Queues', workspace: 'users', childItems: [
      { label: 'Role Approvals', href: '/apps/role-approvals', workspace: 'users' },
      { label: 'Restriction Approvals', href: '/apps/restriction-approvals', workspace: 'users' },
      { label: 'Configuration and Policy Review', href: '/apps/permissions?section=configuration', workspace: 'users' }
    ] }]
  },
  {
    groupLabel: 'Settings',
    items: [{ icon: 'Settings2', label: 'Platform Settings', workspace: 'business_settings', childItems: [
      { label: 'Global Business Settings', href: '/apps/global-business-settings', workspace: 'business_settings' },
      { label: 'My Profile and Account', href: '/pages/user-settings?setting=general' }
    ] }]
  },
  { groupLabel: 'Audit Trail', items: [{ icon: 'ScrollText', label: 'Audit Trail', href: '/apps/audit-trail', workspace: 'audit' }] }
]

