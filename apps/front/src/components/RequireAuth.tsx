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
  return <Outlet />
}
