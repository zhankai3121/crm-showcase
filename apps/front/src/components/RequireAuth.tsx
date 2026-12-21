import { Navigate, Outlet, useLocation } from 'react-router-dom'
import { useAuth } from '@/auth'

export default function RequireAuth() {
  const { agent, loading } = useAuth()
  const location = useLocation()

  if (loading) {
    return <div className="grid h-screen place-items-center font-mono text-sm text-content-faint">載入中…</div>
  }
  if (!agent) {
    return <Navigate to="/login" replace state={{ from: location }} />
  }
  // 首次登入未設定帳密 → 鎖在 /setup,設定完才放行。
  if (agent.must_change_credentials && location.pathname !== '/setup') {
    return <Navigate to="/setup" replace />
  }
  // 角色被要求 2FA 但還沒啟用 → 鎖在「設定 → 帳號安全」。後端同樣會擋(403),這裡只是別讓人撞牆。
  if (!agent.must_change_credentials && agent.two_factor_required && !agent.two_factor_enabled && location.pathname !== '/settings') {
    return <Navigate to="/settings?tab=security" replace />
  }
  return <Outlet />
}
