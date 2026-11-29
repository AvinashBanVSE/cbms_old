// Next Imports
import { useRouter } from 'next/navigation'

// Third-party Imports
import { KeyRoundIcon, LogOutIcon, UserIcon } from 'lucide-react'

// Component Imports
import { Avatar, AvatarFallback } from '@/components/ui/avatar'
import { Button } from '@/components/ui/button'
import {
  DropdownMenu,
  DropdownMenuContent,
  DropdownMenuGroup,
  DropdownMenuItem,
  DropdownMenuLabel,
  DropdownMenuSeparator,
  DropdownMenuTrigger
} from '@/components/ui/dropdown-menu'
import { useSession } from '@/contexts/sessionContext'

const ProfileDropdown = () => {
  const router = useRouter()
  const { context, logout } = useSession()

  const identity = context?.identity
  const code = identity?.code ?? '—'
  const email = identity?.email ?? ''
  const initials = identity ? code.slice(0, 2).toUpperCase() : '…'

  const handleLogout = async () => {
    await logout()
    router.replace('/pages/auth/login-v3')
  }

  return (
    <DropdownMenu>
      <DropdownMenuTrigger
        render={<Button variant='ghost' size='icon' className='relative rounded-full hover:bg-transparent' />}
      >
        <Avatar>
          <AvatarFallback>{initials}</AvatarFallback>
        </Avatar>
        <span className='ring-card absolute right-0 bottom-0 block size-2 rounded-full bg-green-600 ring-2' />
      </DropdownMenuTrigger>
      <DropdownMenuContent align='end' className='w-60'>
        <DropdownMenuGroup>
          <DropdownMenuLabel className='flex items-center gap-4 px-2 py-2.5 font-normal'>
            <div className='relative'>
              <Avatar className='size-10'>
                <AvatarFallback>{initials}</AvatarFallback>
              </Avatar>
              <span className='ring-card absolute right-0 bottom-0 block size-2 rounded-full bg-green-600 ring-2' />
            </div>
            <div className='flex flex-1 flex-col items-start'>
              <span className='text-foreground text-base font-semibold tabular-nums'>{code}</span>
              <span className='text-muted-foreground text-sm truncate'>{email}</span>
            </div>
          </DropdownMenuLabel>
        </DropdownMenuGroup>

        <DropdownMenuSeparator />

        <DropdownMenuGroup>
          <DropdownMenuItem onClick={() => router.push('/pages/user-settings?setting=general')}>
            <UserIcon />
            <span>My Profile</span>
          </DropdownMenuItem>
          <DropdownMenuItem onClick={() => router.push('/pages/user-settings?setting=security')}>
            <KeyRoundIcon />
            <span>Account Security</span>
          </DropdownMenuItem>
          <DropdownMenuItem variant='destructive' onClick={() => void handleLogout()}>
            <LogOutIcon />
            <span>Sign out</span>
          </DropdownMenuItem>
        </DropdownMenuGroup>
      </DropdownMenuContent>
    </DropdownMenu>
  )
}

export default ProfileDropdown
