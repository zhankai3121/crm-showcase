import { Navigate, Outlet, useLocation } from 'react-router-dom'
import { useAuth } from '@/auth'

export default function RequireAuth() {
  const { member, loading } = useAuth()
  const location = useLocation()

  if (loading) {
    return <div className="grid h-screen place-items-center font-mono text-sm text-content-faint">載入中…</div>
  }
  if (!member) {
    return <Navigate to="/login" replace state={{ from: location }} />
  }
  // 首次登入 / 被重置 → 鎖在 /setup 強制改密碼,改完才放行。
  if (member.must_change_password && location.pathname !== '/setup') {
    return <Navigate to="/setup" replace />
  }
  return <Outlet />
}
