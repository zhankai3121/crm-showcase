import { useRef, useState, type FormEvent } from 'react'
import { Link, Navigate, useNavigate, useSearchParams } from 'react-router-dom'
import { Button, Input } from '@heroui/react'
import { useGSAP } from '@gsap/react'
import gsap from 'gsap'
import { useAuth } from '@/auth'
import { apiError } from '@/lib/api'
import { useBranding } from '@/lib/branding'
import { createSubscribeCheckout } from '@/lib/self'
import { toastOk } from '@/lib/toast'

/** 公開會員自助註冊頁:帶 ?plan=<id> 時註冊完直接導向假收銀台結帳一條龍。 */
export default function Register() {
  const { register, member } = useAuth()
  const { namePrimary, nameSecondary, fullName, logoUrl } = useBranding()
  const navigate = useNavigate()
  const [searchParams] = useSearchParams()
  const selectedPlanId = Number(searchParams.get('plan') || 0)

  const [name, setName] = useState('')
  const [email, setEmail] = useState('')
  const [company, setCompany] = useState('')
  const [password, setPassword] = useState('')
  const [confirm, setConfirm] = useState('')
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)
  const root = useRef<HTMLDivElement>(null)

  useGSAP(
    () => {
      gsap.from('.reg', { y: 16, autoAlpha: 0, duration: 0.45, ease: 'power3.out', stagger: 0.06 })
    },
    { scope: root },
  )

  if (member) return <Navigate to="/plans" replace />

  const submit = async (e: FormEvent) => {
    e.preventDefault()
    setBusy(true)
    setError('')
    try {
      await register({
        name,
        email,
        company: company.trim() || undefined,
        password,
        password_confirmation: confirm,
      })
      toastOk('帳號建立成功', selectedPlanId > 0 ? '正在前往收銀台完成訂閱結帳…' : '歡迎加入,請選擇訂閱方案。')

      if (selectedPlanId > 0) {
        try {
          const created = await createSubscribeCheckout(selectedPlanId)
          navigate(`/mock-checkout/${encodeURIComponent(created.transaction.merchant_trade_no)}`, { replace: true })
          return
        } catch {
          // 若假金流未開或方案不可用,退回方案頁
        }
      }
      navigate('/plans', { replace: true })
    } catch (err) {
      setError(apiError(err, '註冊失敗'))
    } finally {
      setBusy(false)
    }
  }

  return (
    <main id="member-register-page" ref={root} className="grid min-h-screen place-items-center px-4 py-10">
      <div className="w-full max-w-sm">
        <div id="member-register-brand" className="reg mb-6 flex flex-col items-center text-center">
          {logoUrl ? (
            <img src={logoUrl} alt={fullName} className="mb-3 h-12 w-12 rounded-lg object-contain" />
          ) : (
            <div className="mb-3 h-12 w-12 rounded-lg bg-accent shadow-card" />
          )}
          <h1 id="member-register-title" className="font-display text-2xl font-bold text-content">
            {namePrimary}
            {nameSecondary && <span className="ml-1 font-normal text-content-muted">{nameSecondary}</span>}
          </h1>
          <p id="member-register-subtitle" className="mt-1 text-sm text-content-muted">
            {selectedPlanId > 0 ? '建立帳號後立即完成方案訂閱與開通' : '註冊會員帳號以訂閱 API 服務'}
          </p>
        </div>

        <form
          id="member-register-form"
          onSubmit={submit}
          className="reg space-y-3.5 rounded-lg border border-border bg-surface p-7 shadow-card"
        >
          <Input
            id="member-register-name"
            label="姓名"
            value={name}
            onValueChange={setName}
            variant="bordered"
            autoFocus
            isRequired
          />
          <Input
            id="member-register-email"
            label="電子郵件"
            type="email"
            value={email}
            onValueChange={setEmail}
            variant="bordered"
            isRequired
          />
          <Input
            id="member-register-company"
            label="公司名稱(選填)"
            value={company}
            onValueChange={setCompany}
            variant="bordered"
          />
          <Input
            id="member-register-password"
            label="密碼(至少 8 碼)"
            type="password"
            value={password}
            onValueChange={setPassword}
            variant="bordered"
            isRequired
          />
          <Input
            id="member-register-password-confirm"
            label="確認密碼"
            type="password"
            value={confirm}
            onValueChange={setConfirm}
            variant="bordered"
            isRequired
          />
          {error && (
            <p id="member-register-error" className="text-sm text-danger">
              {error}
            </p>
          )}
          <Button id="member-register-submit-btn" type="submit" color="primary" className="w-full font-semibold" isLoading={busy}>
            {selectedPlanId > 0 ? '建立帳號並前往付款' : '建立帳號'}
          </Button>

          <div id="member-register-links" className="flex items-center justify-between pt-2 text-xs text-content-muted">
            <Link id="member-register-to-login" to="/login" className="text-accent hover:underline">
              已有帳號？前往登入
            </Link>
            <Link id="member-register-to-pricing" to="/pricing" className="hover:underline">
              檢視定價方案
            </Link>
          </div>
        </form>
      </div>
    </main>
  )
}
