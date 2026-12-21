import { useRef, useState, type FormEvent } from 'react'
import { Navigate, useLocation, useNavigate } from 'react-router-dom'
import { Button, Input } from '@heroui/react'
import { useGSAP } from '@gsap/react'
import gsap from 'gsap'
import { isTwoFactorChallenge, useAuth, type Agent } from '@/auth'
import { apiError } from '@/lib/api'
import { useBranding } from '@/lib/branding'

export default function Login() {
  const { login, loginTwoFactor, agent } = useAuth()
  const { namePrimary, nameSecondary, fullName, logoUrl } = useBranding()
  const navigate = useNavigate()
  const location = useLocation() as { state?: { from?: { pathname: string } } }
  const [email, setEmail] = useState('')
  const [password, setPassword] = useState('')
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)
  // 密碼過了、還差 TOTP 時切到第二段(後端此時尚未建立登入狀態)。
  const [needsCode, setNeedsCode] = useState(false)
  const [code, setCode] = useState('')
  const root = useRef<HTMLDivElement>(null)

  useGSAP(
    () => {
      gsap.from('.lin', { y: 16, autoAlpha: 0, duration: 0.5, ease: 'power3.out', stagger: 0.08 })
    },
    { scope: root },
  )

  if (agent) return <Navigate to="/" replace />

  const goNext = (next: Agent) => {
    if (next.must_change_credentials) {
      navigate('/setup', { replace: true })
    } else {
      navigate(location.state?.from?.pathname ?? '/', { replace: true })
    }
  }

  const submit = async (e: FormEvent) => {
    e.preventDefault()
    setBusy(true)
    setError('')
    try {
      if (needsCode) {
        goNext(await loginTwoFactor(code))
        return
      }
      const next = await login(email, password)
      if (isTwoFactorChallenge(next)) {
        setNeedsCode(true)
        return
      }
      goNext(next)
    } catch (err) {
      setError(apiError(err, '登入失敗'))
    } finally {
      setBusy(false)
    }
  }

  return (
    <main ref={root} className="grid min-h-screen place-items-center px-4">
      <div className="w-full max-w-sm">
        <div className="lin mb-8 flex items-center gap-3">
          {logoUrl ? (
            <img src={logoUrl} alt={fullName} className="h-9 w-9 rounded-lg object-contain" />
          ) : (
            <div className="h-9 w-9 rounded-lg bg-accent shadow-glow" />
          )}
          <div>
            <div className="font-display text-xl font-bold text-content">
              {namePrimary}
              {nameSecondary && <span className="ml-1 font-normal text-content-muted">{nameSecondary}</span>}
            </div>
            <div className="font-mono text-xs text-content-faint">control plane · dbap</div>
          </div>
        </div>

        <form
          onSubmit={submit}
          className="lin space-y-4 rounded-lg border border-border bg-surface/80 p-6 shadow-card backdrop-blur"
        >
          <h1 className="font-display text-lg font-semibold text-content">
            {needsCode ? '兩步驟驗證' : '管理員登入'}
          </h1>
          {needsCode ? (
            <>
              <p className="text-sm text-content-muted">
                輸入驗證器 App 上的 6 位數碼;手機不在身邊時可用備援碼。
              </p>
              <Input
                label="驗證碼"
                type="text"
                value={code}
                onValueChange={setCode}
                variant="bordered"
                inputMode="numeric"
                autoComplete="one-time-code"
                autoFocus
                isRequired
              />
            </>
          ) : (
            <>
              <Input
                label="帳號"
                type="text"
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
            </>
          )}
          {error && <p className="text-sm text-danger">{error}</p>}
          <Button type="submit" color="primary" className="w-full font-semibold" isLoading={busy}>
            {needsCode ? '驗證並登入' : '登入'}
          </Button>
        </form>

      </div>
    </main>
  )
}
