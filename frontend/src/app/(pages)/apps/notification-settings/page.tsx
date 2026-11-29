'use client'

import { useSearchParams } from 'next/navigation'

import { NotificationSettings } from '@/views/apps/authorization/notification-settings'

export default function NotificationSettingsPage() {
  const params = useSearchParams()

  return <NotificationSettings initialBusiness={params.get('business') ?? undefined} />
}
