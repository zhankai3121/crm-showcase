import { useRef, useState, type FormEvent } from 'react'
import { Navigate, useNavigate } from 'react-router-dom'
import { Button, Input } from '@heroui/react'
import { useGSAP } from '@gsap/react'
import gsap from 'gsap'
import { useAuth } from '@/auth'
import { apiError } from '@/lib/api'

// 首次登入 / 被管理員重置後,強制設定自己的新密碼。
export default function SetupPassword() {
  const { member, setPassword } = useAuth()
  const navigate = useNavigate()
  const [pw, setPw] = useState('')
  const [confirm, setConfirm] = useState('')
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)
  const root = useRef<HTMLDivElement>(null)

  useGSAP(
    () => {
      gsap.from('.lin', { y: 18, autoAlpha: 0, duration: 0.5, ease: 'power3.out', stagger: 0.08 })
    },
    { scope: root },
  )

  // 沒登入 → 回登入頁;已不需改密碼 → 回首頁。
  if (!member) return <Navigate to="/login" replace />
  if (!member.must_change_password) return <Navigate to="/" replace />

  const submit = async (e: FormEvent) => {
    e.preventDefault()
    if (pw !== confirm) {
      setError('兩次密碼不一致')
      return
    }
    setBusy(true)
    setError('')
    try {
      await setPassword(pw, confirm)
      navigate('/', { replace: true })
    } catch (err) {
      setError(apiError(err, '設定失敗'))
    } finally {
      setBusy(false)
    }
  }

  return (
    <main ref={root} className="grid min-h-screen place-items-center px-4">
      <div className="w-full max-w-sm">
        <div className="lin mb-8 text-center">
          <div className="font-display text-2xl font-bold text-content">設定新密碼</div>
          <div className="mt-1 text-sm text-content-muted">首次登入請設定你的專屬密碼</div>
        </div>

        <form onSubmit={submit} className="lin space-y-4 rounded-lg border border-border bg-surface p-7 shadow-card">
          <Input
            label="新密碼"
            type="password"
            value={pw}
            onValueChange={setPw}
            variant="bordered"
            description="至少 8 個字元"
            autoFocus
            isRequired
          />
          <Input
            label="確認新密碼"
            type="password"
            value={confirm}
            onValueChange={setConfirm}
            variant="bordered"
            isRequired
          />
          {error && <p className="text-sm text-danger">{error}</p>}
          <Button type="submit" color="primary" className="w-full font-semibold" isLoading={busy}>
            設定並進入
          </Button>
        </form>
      </div>
    </main>
  )
}
