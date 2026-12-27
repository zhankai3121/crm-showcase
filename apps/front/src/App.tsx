import { lazy, Suspense } from 'react'
import { Navigate, Route, Routes } from 'react-router-dom'
import { ApplyBranding } from '@/components/ApplyBranding'
import RequireAuth from '@/components/RequireAuth'
import Shell from '@/components/layout/Shell'
import { PageFallback } from '@/components/ui/PageFallback'

/*
 * 每頁一個 chunk(lazy)。全部靜態 import 時整包 ~1.2 MB,登入頁也得先下載
 * 稽核 / 異常 / 系統設定的程式碼;拆開後首屏只載入實際要看的那一頁。
 * 登入 / Shell 不拆:一定會用到,拆了反而多一次往返。
 */
const Login = lazy(() => import('@/pages/Login'))
const Setup = lazy(() => import('@/pages/Setup'))
const Dashboard = lazy(() => import('@/pages/Dashboard'))
const Members = lazy(() => import('@/pages/Members'))
const MemberDetail = lazy(() => import('@/pages/MemberDetail'))
const SubAdmins = lazy(() => import('@/pages/SubAdmins'))
const RelationExplorer = lazy(() => import('@/pages/RelationExplorer'))
const Plans = lazy(() => import('@/pages/Plans'))
const Subscriptions = lazy(() => import('@/pages/Subscriptions'))
const ApiKeys = lazy(() => import('@/pages/ApiKeys'))
const Features = lazy(() => import('@/pages/Features'))
const Invoices = lazy(() => import('@/pages/Invoices'))
const Audit = lazy(() => import('@/pages/Audit'))
const Notifications = lazy(() => import('@/pages/Notifications'))
const Anomalies = lazy(() => import('@/pages/Anomalies'))
const Settings = lazy(() => import('@/pages/Settings'))
const System = lazy(() => import('@/pages/System'))

export default function App() {
  return (
    <>
      <ApplyBranding />
      <Suspense fallback={<PageFallback />}>
        <Routes>
          <Route path="/login" element={<Login />} />
          <Route element={<RequireAuth />}>
            <Route path="/setup" element={<Setup />} />
            <Route element={<Shell />}>
              <Route path="/" element={<Dashboard />} />
              <Route path="/members" element={<Members />} />
              <Route path="/members/:id" element={<MemberDetail />} />
              <Route path="/sub-admins" element={<SubAdmins />} />
              <Route path="/relations" element={<RelationExplorer />} />
              <Route path="/plans" element={<Plans />} />
              <Route path="/subscriptions" element={<Subscriptions />} />
              <Route path="/api-keys" element={<ApiKeys />} />
              <Route path="/features" element={<Features />} />
              <Route path="/invoices" element={<Invoices />} />
              <Route path="/audit" element={<Audit />} />
              <Route path="/notifications" element={<Notifications />} />
              <Route path="/anomalies" element={<Anomalies />} />
              <Route path="/settings" element={<Settings />} />
              <Route path="/system" element={<System />} />
            </Route>
          </Route>
          <Route path="*" element={<Navigate to="/" replace />} />
        </Routes>
      </Suspense>
    </>
  )
}
