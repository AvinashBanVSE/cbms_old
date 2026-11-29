'use client'

import { useEffect, useState, type ReactNode } from 'react'

import Link from 'next/link'
import { formatDistanceToNow } from 'date-fns'

import { BuildingIcon, ClockIcon, LayersIcon, StoreIcon, WarehouseIcon } from 'lucide-react'

import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card'
import { Skeleton } from '@/components/ui/skeleton'
import { fetchMainPortalDashboard, type DashboardPayload } from '@/api/mainPortalDashboard'
import { useSession } from '@/contexts/sessionContext'

type Stat = {
  label: string
  value: string
  description: string
  icon: ReactNode
  iconClassName: string
}

// Business-overview tiles (§5). Counts come from the backend projection and are never invented
// client-side; a null overview means the User lacks `business_structure.view`.
function businessOverviewStats(overview: DashboardPayload['business_overview']): Stat[] {
  return [
    {
      label: 'Sub-Portals',
      value: String(overview?.sub_portals ?? 0),
      description: 'Provider service-provider portals',
      icon: <LayersIcon />,
      iconClassName: 'bg-chart-2/10 text-chart-2'
    },
    {
      label: 'Organizations',
      value: String(overview?.organizations ?? 0),
      description: 'Business organizations',
      icon: <BuildingIcon />,
      iconClassName: 'bg-chart-1/10 text-chart-1'
    },
    {
      label: 'Distributors',
      value: String(overview?.distributors ?? 0),
      description: 'Distribution network',
      icon: <WarehouseIcon />,
      iconClassName: 'bg-chart-3/10 text-chart-3'
    },
    {
      label: 'Shops',
      value: String(overview?.shops ?? 0),
      description: 'Retail shops',
      icon: <StoreIcon />,
      iconClassName: 'bg-chart-4/10 text-chart-4'
    }
  ]
}

function OverviewTile({ stat }: { stat: Stat }) {
  return (
    <Card>
      <CardHeader>
        <div className='flex items-center justify-between'>
          <CardTitle className='text-sm font-medium text-muted-foreground'>{stat.label}</CardTitle>
          <div className={`flex size-8 items-center justify-center rounded-full ${stat.iconClassName}`}>{stat.icon}</div>
        </div>
      </CardHeader>
      <CardContent>
        <div className='text-2xl font-semibold tabular-nums'>{stat.value}</div>
        <p className='text-xs text-muted-foreground'>{stat.description}</p>
      </CardContent>
    </Card>
  )
}

function ErrorState({ message, onRetry }: { message: string; onRetry: () => void }) {
  return (
    <div className='flex min-h-[40vh] flex-col items-center justify-center gap-3 text-center'>
      <p className='text-lg font-semibold'>Workspace unavailable</p>
      <p className='text-sm text-muted-foreground'>{message}</p>
      <Button variant='outline' onClick={onRetry}>
        Try again
      </Button>
    </div>
  )
}

function LoadingState() {
  return (
    <div className='flex flex-col gap-6' aria-busy='true'>
      <div className='grid gap-4 sm:grid-cols-2 lg:grid-cols-4'>
        {Array.from({ length: 4 }).map((_, index) => (
          <Skeleton key={index} className='h-36' />
        ))}
      </div>
      <div className='grid gap-4 lg:grid-cols-2'>
        <Skeleton className='h-64' />
        <Skeleton className='h-64' />
      </div>
    </div>
  )
}

function InitialAdministrationGuide({ overview }: { overview: DashboardPayload['business_overview'] }) {
  const steps = [
    { label: 'Portal installation', detail: 'Completed before this authenticated session.', status: 'Completed' },
    { label: 'Owner Account establishment', detail: 'The current authenticated Owner session is active.', status: 'Completed' },
    { label: 'Review platform settings', detail: 'Review stable defaults and configure applicable presentation settings.', href: '/apps/global-business-settings', status: 'Recommended' },
    { label: 'Review services and modules', detail: 'Configure only the service and module availability required by the platform.', href: '/apps/service-catalogue', status: 'Optional' },
    { label: 'Create an eligible Business Entity', detail: overview === null ? 'Business structure visibility is unavailable for this account.' : 'Sub-Portal and direct Main Portal Organization creation are independent choices.', href: '/apps/business-structure', status: overview === null ? 'Unavailable' : 'Available' }
  ]

  return <Card>
    <CardHeader><CardTitle>Initial administration</CardTitle><CardDescription>Guidance reflects current authoritative state. Recommended steps do not create business prerequisites.</CardDescription></CardHeader>
    <CardContent className='space-y-3'>
      {steps.map(step => <div className='flex items-start justify-between gap-4 rounded-lg border p-3' key={step.label}>
        <div><p className='text-sm font-medium'>{step.href ? <Link className='underline underline-offset-4' href={step.href}>{step.label}</Link> : step.label}</p><p className='text-xs text-muted-foreground'>{step.detail}</p></div>
        <Badge variant={step.status === 'Completed' ? 'default' : step.status === 'Unavailable' ? 'destructive' : 'secondary'}>{step.status}</Badge>
      </div>)}
    </CardContent>
  </Card>
}

function PendingApprovals({ data }: { data: DashboardPayload['pending_approvals'] }) {
  return (
    <Card>
      <CardHeader>
        <CardTitle>Pending approvals</CardTitle>
        <CardDescription>Requests you are eligible to review. Decisions stay governed by approval policy.</CardDescription>
      </CardHeader>
      <CardContent className='space-y-3'>
        {data.length === 0 ? (
          <p className='text-sm text-muted-foreground'>No pending approvals require your attention.</p>
        ) : (
          data.map(approval => (
            <div key={approval.id} className='flex items-center justify-between rounded-lg border p-3'>
              <div className='space-y-1'>
                <div className='text-sm font-medium'>{approval.operation}</div>
                <div className='text-xs text-muted-foreground'>
                  {formatDistanceToNow(new Date(approval.created_at), { addSuffix: true })}
                </div>
              </div>
              <Badge variant={approval.can_decide ? 'default' : 'secondary'} className='capitalize'>
                {approval.can_decide ? 'Awaiting your decision' : 'Review only'}
              </Badge>
            </div>
          ))
        )}
      </CardContent>
    </Card>
  )
}

function RecentActivity({ data }: { data: DashboardPayload['recent_activity'] }) {
  return (
    <Card>
      <CardHeader>
        <CardTitle>Recent activity</CardTitle>
        <CardDescription>Latest Main Portal audit-trail entries you are authorized to view.</CardDescription>
      </CardHeader>
      <CardContent className='space-y-3'>
        {data === null || data.length === 0 ? (
          <p className='text-sm text-muted-foreground'>No recent activity is available.</p>
        ) : (
          data.map(event => (
            <div key={`${event.recorded_at}-${event.action}`} className='flex items-center justify-between gap-4 rounded-lg border p-3'>
              <div className='flex items-center gap-2'>
                <ClockIcon className='size-4 text-muted-foreground' />
                <span className='text-sm'>{event.action}</span>
              </div>
              <span className='text-xs text-muted-foreground'>
                {formatDistanceToNow(new Date(event.recorded_at), { addSuffix: true })}
              </span>
            </div>
          ))
        )}
      </CardContent>
    </Card>
  )
}

const MainPortalDashboardView = () => {
  const { context } = useSession()
  const [payload, setPayload] = useState<DashboardPayload | null>(null)
  const [error, setError] = useState<string | null>(null)
  const [loading, setLoading] = useState(true)

  const load = async () => {
    try {
      setLoading(true)
      setError(null)
      setPayload(await fetchMainPortalDashboard())
    } catch (e) {
      setError(e instanceof Error ? e.message : 'Failed to load the workspace.')
    } finally {
      setLoading(false)
    }
  }

  useEffect(() => {
    const timer = window.setTimeout(() => void load(), 0)

    return () => window.clearTimeout(timer)
  }, [])

  if (loading) return <LoadingState />

  if (error || payload === null) return <ErrorState message={error ?? 'No workspace data.'} onRetry={() => void load()} />

  return (
    <div className='space-y-6'>
      <div>
        <h1 className='text-2xl font-semibold'>Main Portal Dashboard</h1>
        <p className='text-sm text-muted-foreground'>
          Signed in as {context?.identity.code} · {context?.identity.email}
        </p>
      </div>

      <InitialAdministrationGuide overview={payload.business_overview} />

      {payload.business_overview === null ? (
        <p className='text-sm text-muted-foreground'>Business structure visibility is not authorized for your account.</p>
      ) : (
        <div className='grid gap-4 sm:grid-cols-2 lg:grid-cols-4'>
          {businessOverviewStats(payload.business_overview).map(stat => (
            <OverviewTile key={stat.label} stat={stat} />
          ))}
        </div>
      )}

      <div className='grid gap-4 lg:grid-cols-2'>
        <PendingApprovals data={payload.pending_approvals} />
        <RecentActivity data={payload.recent_activity} />
      </div>
    </div>
  )
}

export default MainPortalDashboardView
