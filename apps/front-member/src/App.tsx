import { lazy, Suspense } from 'react'
import { Navigate, Route, Routes } from 'react-router-dom'
import RequireAuth from '@/components/RequireAuth'
import MemberLayout from '@/components/MemberLayout'
import { PageFallback } from '@/components/ui/PageFallback'

/*
 * 每頁一個 chunk(lazy)。全部靜態 import 時整包 ~830 kB,只想登入的人也得先下載
 * 帳單表格與金鑰頁的程式碼;拆開後首屏只載入實際要看的那一頁。
 */
const Login = lazy(() => import('@/pages/Login'))
const Register = lazy(() => import('@/pages/Register'))
const PublicPricing = lazy(() => import('@/pages/PublicPricing'))
const SetupPassword = lazy(() => import('@/pages/SetupPassword'))
const Dashboard = lazy(() => import('@/pages/Dashboard'))
const Plans = lazy(() => import('@/pages/Plans'))
const MockCheckout = lazy(() => import('@/pages/MockCheckout'))
const Invoices = lazy(() => import('@/pages/Invoices'))
const ApiKeys = lazy(() => import('@/pages/ApiKeys'))

export default function App() {
  return (
    <Suspense fallback={<PageFallback />}>
      <Routes>
        <Route path="/login" element={<Login />} />
        <Route path="/register" element={<Register />} />
        <Route path="/pricing" element={<PublicPricing />} />
        <Route element={<RequireAuth />}>
          {/* 首次登入 / 被重置 → 強制設定新密碼(SetupPassword 自行導向)。 */}
          <Route path="/setup" element={<SetupPassword />} />
          {/* 自助外殼(頁首 + 導覽)包住各頁。 */}
          <Route element={<MemberLayout />}>
            <Route path="/" element={<Dashboard />} />
            <Route path="/plans" element={<Plans />} />
            <Route path="/mock-checkout/:merchantTradeNo" element={<MockCheckout />} />
            <Route path="/invoices" element={<Invoices />} />
            <Route path="/api-keys" element={<ApiKeys />} />
          </Route>
        </Route>
        <Route path="*" element={<Navigate to="/" replace />} />
      </Routes>
    </Suspense>
  )
}
