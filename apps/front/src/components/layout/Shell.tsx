import { useRef, useState } from 'react'
import { NavLink, Outlet, useNavigate } from 'react-router-dom'
import { Avatar, Button } from '@heroui/react'
import { useGSAP } from '@gsap/react'
import gsap from 'gsap'
import { useAuth } from '@/auth'
import { useBranding } from '@/lib/branding'

const NAV: { to: string; label: string; end?: boolean; perm?: string; owner?: boolean }[] = [
  { to: '/', label: '儀表板', end: true },
  { to: '/members', label: '客戶', perm: 'members.view' },
  { to: '/sub-admins', label: '子管理員', owner: true },
  { to: '/relations', label: '關聯總覽', perm: 'relations.view' },
  { to: '/plans', label: '方案', perm: 'plans.view' },
  { to: '/subscriptions', label: '訂閱', perm: 'subscriptions.view' },
  { to: '/api-keys', label: 'API Keys', perm: 'apikeys.view' },
  { to: '/features', label: '功能', perm: 'features.view' },
  { to: '/invoices', label: '帳單', perm: 'invoices.view' },
  { to: '/audit', label: '稽核', perm: 'audit.view' },
  { to: '/notifications', label: '發信', perm: 'audit.view' },
  { to: '/anomalies', label: '異常', perm: 'audit.view' },
  { to: '/settings', label: '設定' },
  { to: '/system', label: '系統', owner: true },
]

export default function Shell() {
  const { agent, logout, hasRole, can } = useAuth()
  const { namePrimary, nameSecondary, fullName, logoUrl } = useBranding()
  const navigate = useNavigate()
  const root = useRef<HTMLDivElement>(null)
  const [open, setOpen] = useState(false)   // 手機側欄抽屜
  const nav = NAV.filter((item) => {
    if (item.owner) return hasRole('owner')
    if (item.perm) return can(item.perm)
    return true
  })

  useGSAP(
    () => {
      gsap.from('.nav-item', { x: -12, autoAlpha: 0, duration: 0.4, ease: 'power3.out', stagger: 0.05 })
    },
    { scope: root },
  )

  return (
    <div ref={root} className="flex h-screen overflow-hidden">
      {/* 手機抽屜背幕 */}
      {open && <div className="fixed inset-0 z-30 bg-black/60 backdrop-blur-sm md:hidden" onClick={() => setOpen(false)} />}

      <aside
        className={
          'fixed inset-y-0 left-0 z-40 flex w-60 shrink-0 flex-col border-r border-border bg-bg-elevated/95 backdrop-blur ' +
          'transition-transform duration-200 md:static md:bg-bg-elevated/60 md:translate-x-0 ' +
          (open ? 'translate-x-0' : '-translate-x-full')
        }
      >
        <div className="flex items-center gap-2 px-5 py-5">
          {logoUrl ? (
            <img src={logoUrl} alt={fullName} className="h-7 w-7 rounded object-contain" />
          ) : (
            <div className="h-7 w-7 rounded bg-accent shadow-glow" />
          )}
          <span className="font-display text-lg font-bold text-content">
            {namePrimary}
            {nameSecondary && <span className="ml-1 font-normal text-content-muted">{nameSecondary}</span>}
          </span>
        </div>
        <nav className="flex-1 space-y-1 overflow-y-auto px-3 py-2">
          {nav.map((item) => (
            <NavLink
              key={item.to}
              to={item.to}
              end={item.end}
              onClick={() => setOpen(false)}
              className={({ isActive }) =>
                'nav-item block rounded-md px-3 py-2 text-sm font-medium transition-colors ' +
                (isActive ? 'bg-accent/15 text-accent' : 'text-content-muted hover:bg-surface-2 hover:text-content')
              }
            >
              {item.label}
            </NavLink>
          ))}
        </nav>
        <div className="border-t border-border px-5 py-3 font-mono text-xs text-content-faint">v0 · dev</div>
      </aside>

      <div className="flex flex-1 flex-col overflow-hidden">
        <header className="flex items-center justify-between gap-2 border-b border-border bg-bg-elevated/40 px-4 py-3 backdrop-blur md:px-6">
          <div className="flex items-center gap-2">
            <button
              type="button"
              aria-label="選單"
              onClick={() => setOpen(true)}
              className="rounded-md p-2 text-content-muted hover:bg-surface-2 hover:text-content md:hidden"
            >
              <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round">
                <line x1="3" y1="6" x2="21" y2="6" />
                <line x1="3" y1="12" x2="21" y2="12" />
                <line x1="3" y1="18" x2="21" y2="18" />
              </svg>
            </button>
            {/* 後端位址不再是設定值:一律同網域相對路徑,由 nginx / vite proxy 轉給 dbap */}
            <div className="hidden font-mono text-xs text-content-faint lg:block">{location.host}/admin</div>
          </div>
          <div className="flex items-center gap-2 sm:gap-3">
            <div className="hidden text-right leading-tight sm:block">
              <div className="text-sm text-content">{agent?.name}</div>
              <div className="font-mono text-xs text-content-faint">{agent?.roles.join(', ')}</div>
            </div>
            <Avatar size="sm" name={agent?.name ?? '?'} className="bg-accent/20 text-accent" />
            <Button
              size="sm"
              variant="flat"
              onPress={async () => {
                await logout()
                navigate('/login')
              }}
            >
              登出
            </Button>
          </div>
        </header>
        <main className="flex-1 overflow-y-auto px-4 py-4 md:px-6 md:py-6">
          <Outlet />
        </main>
      </div>
    </div>
  )
}
