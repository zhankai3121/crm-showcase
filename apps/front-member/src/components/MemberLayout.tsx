import { NavLink, Outlet } from 'react-router-dom'
import { Button } from '@heroui/react'
import { useAuth } from '@/auth'
import { useBranding } from '@/lib/branding'

const NAV = [
  { to: '/', label: '總覽', end: true, id: 'member-nav-overview' },
  { to: '/plans', label: '方案', id: 'member-nav-plans' },
  { to: '/invoices', label: '帳單', id: 'member-nav-invoices' },
  { to: '/api-keys', label: 'API 金鑰', id: 'member-nav-api-keys' },
]

// 會員自助外殼:品牌頁首 + 分頁導覽 + 內容出口。
export default function MemberLayout() {
  const { member, logout } = useAuth()
  const { namePrimary, nameSecondary, logoUrl } = useBranding()

  return (
    <div className="min-h-screen bg-bg">
      <header className="sticky top-0 z-10 border-b border-border bg-surface/90 backdrop-blur">
        <div className="mx-auto flex max-w-5xl items-center justify-between px-6 py-4">
          <div className="flex items-center gap-2">
            <img src={logoUrl || '/brand-logo.svg'} alt="" className="h-6 w-6 rounded object-contain" />
            <span className="font-display text-lg font-bold text-content">
              {namePrimary}
              {nameSecondary && <span className="ml-1 font-normal text-content-muted">{nameSecondary}</span>}
            </span>
          </div>
          <div className="flex items-center gap-4">
            <span className="hidden text-sm text-content-muted sm:inline">{member?.name}</span>
            <Button size="sm" variant="bordered" onPress={() => void logout()}>
              登出
            </Button>
          </div>
        </div>
        <nav className="mx-auto flex max-w-5xl gap-1 px-4">
          {NAV.map((n) => (
            <NavLink
              key={n.to}
              id={n.id}
              to={n.to}
              end={n.end}
              className={({ isActive }) =>
                `border-b-2 px-4 py-3 text-sm font-medium transition-colors ${
                  isActive
                    ? 'border-accent text-accent'
                    : 'border-transparent text-content-muted hover:text-content'
                }`
              }
            >
              {n.label}
            </NavLink>
          ))}
        </nav>
      </header>

      <main className="mx-auto max-w-5xl px-6 py-8">
        <Outlet />
      </main>
    </div>
  )
}
