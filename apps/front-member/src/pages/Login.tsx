import { useRef, useState, type FormEvent } from 'react'
import { Link, Navigate, useLocation, useNavigate, useSearchParams } from 'react-router-dom'
import { Button, Input } from '@heroui/react'
import { useGSAP } from '@gsap/react'
import gsap from 'gsap'
import { useAuth } from '@/auth'
import { apiError } from '@/lib/api'
import { useBranding } from '@/lib/branding'
import { BROKER_SIGN_IN_URL, brokerErrorMessage } from '@/lib/broker'

export default function Login() {
  const { login, member } = useAuth()
  const { namePrimary, nameSecondary, fullName, logoUrl, googleLogin } = useBranding()
  const navigate = useNavigate()
  const location = useLocation() as { state?: { from?: { pathname: string } } }
  const [searchParams] = useSearchParams()
  const [email, setEmail] = useState('')
  const [password, setPassword] = useState('')
  // Google 登入被拒時,callback 轉回 /login?broker_error=<代碼>。
  const [error, setError] = useState(() => {
    const code = searchParams.get('broker_error')
    return code ? brokerErrorMessage(code) : ''
  })
  const [busy, setBusy] = useState(false)
  const root = useRef<HTMLDivElement>(null)

  useGSAP(
    () => {
      gsap.from('.lin', { y: 18, autoAlpha: 0, duration: 0.5, ease: 'power3.out', stagger: 0.08 })
    },
    { scope: root },
  )

  if (member) return <Navigate to="/" replace />

  const submit = async (e: FormEvent) => {
    e.preventDefault()
    setBusy(true)
    setError('')
    try {
      await login(email, password)
      navigate(location.state?.from?.pathname ?? '/', { replace: true })
    } catch (err) {
      setError(apiError(err, '登入失敗'))
    } finally {
      setBusy(false)
    }
  }

  return (
    <main ref={root} className="grid min-h-screen place-items-center px-4">
      <div className="w-full max-w-sm">
        <div className="lin mb-8 flex flex-col items-center text-center">
          {logoUrl ? (
            <img src={logoUrl} alt={fullName} className="mb-4 h-14 w-14 rounded-lg object-contain" />
          ) : (
            <div className="mb-4 h-14 w-14 rounded-lg bg-accent shadow-card" />
          )}
          <h1 className="font-display text-2xl font-bold text-content">
            {namePrimary}
            {nameSecondary && <span className="ml-1 font-normal text-content-muted">{nameSecondary}</span>}
          </h1>
          <p className="mt-1 text-sm text-content-muted">登入以管理你的訂閱</p>
        </div>

        <form
          onSubmit={submit}
          className="lin space-y-4 rounded-lg border border-border bg-surface p-7 shadow-card"
        >
          <Input
            label="電子郵件"
            type="email"
            value={email}
            onValueChange={setEmail}
            variant="bordered"
            autoFocus
            isRequired
          />
          <Input
            label="密碼"
            type="password"
            value={password}
            onValueChange={setPassword}
            variant="bordered"
            isRequired
          />
          {error && <p className="text-sm text-danger">{error}</p>}
          <Button type="submit" color="primary" className="w-full font-semibold" isLoading={busy}>
            登入
          </Button>
          {googleLogin && (
            <>
              <div className="flex items-center gap-3 text-xs text-content-faint">
                <span className="h-px flex-1 bg-border" />
                或
                <span className="h-px flex-1 bg-border" />
              </div>
              {/* 整頁導覽(見 lib/broker.ts),不是 XHR。 */}
              <a
                href={BROKER_SIGN_IN_URL}
                className="flex h-10 w-full items-center justify-center rounded-medium border-2 border-default-200 text-sm font-semibold text-content transition-colors hover:bg-default-100"
              >
                使用 Google 登入
              </a>
            </>
          )}
        </form>

        <div id="member-login-footer-links" className="lin mt-5 flex items-center justify-center gap-4 text-xs text-content-muted">
          <Link id="member-login-to-register" to="/register" className="font-medium text-accent hover:underline">
            註冊新帳號
          </Link>
          <span className="text-border">·</span>
          <Link id="member-login-to-pricing" to="/pricing" className="hover:underline">
            瀏覽公開方案
          </Link>
        </div>

        <p className="lin mt-3 text-center text-xs text-content-faint">{fullName} · 會員自助平台</p>
      </div>
    </main>
  )
}
