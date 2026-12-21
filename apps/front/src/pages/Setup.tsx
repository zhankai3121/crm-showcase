import { useRef, useState, type FormEvent } from 'react'
import { Navigate, useNavigate } from 'react-router-dom'
import { Button, Input } from '@heroui/react'
import { useGSAP } from '@gsap/react'
import gsap from 'gsap'
import { useAuth, type Agent } from '@/auth'
import { api, apiError } from '@/lib/api'

// 首次登入(預設 admin)後強制設定自己的帳號 + 密碼。完成才放行進入後台。
export default function Setup() {
  const { agent, applySession } = useAuth()
  const navigate = useNavigate()
  const [account, setAccount] = useState('')
  const [name, setName] = useState('')
  const [password, setPassword] = useState('')
  const [confirm, setConfirm] = useState('')
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)
  const root = useRef<HTMLDivElement>(null)

  useGSAP(
    () => {
      gsap.from('.sin', { y: 16, autoAlpha: 0, duration: 0.5, ease: 'power3.out', stagger: 0.08 })
    },
    { scope: root },
  )

  // 已設定過(非首次)→ 不該進這頁。
  if (agent && !agent.must_change_credentials) return <Navigate to="/" replace />

  const submit = async (e: FormEvent) => {
    e.preventDefault()
    if (password !== confirm) {
      setError('兩次密碼不一致')
      return
    }
    setBusy(true)
    setError('')
    try {
      const { data } = await api.put<{ agent: Agent }>('/account/setup', {
        account,
        name: name || undefined,
        password,
        password_confirmation: confirm,
      })
      applySession(data.agent)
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
        <div className="sin mb-8 flex items-center gap-3">
          <div className="h-9 w-9 rounded-lg bg-accent shadow-glow" />
          <div>
            <div className="font-display text-xl font-bold text-content">
              CRM<span className="text-accent">·</span>console
            </div>
            <div className="font-mono text-xs text-content-faint">首次設定 · 帳號與密碼</div>
          </div>
        </div>

        <form
          onSubmit={submit}
          className="sin space-y-4 rounded-lg border border-border bg-surface/80 p-6 shadow-card backdrop-blur"
        >
          <div>
            <h1 className="font-display text-lg font-semibold text-content">設定你的帳號密碼</h1>
            <p className="mt-1 text-sm text-content-muted">首次登入需設定專屬帳密,以後用這組登入。</p>
          </div>
          <Input label="新帳號" type="text" value={account} onValueChange={setAccount} variant="bordered" autoFocus isRequired />
          <Input label="顯示名稱(留空用帳號)" type="text" value={name} onValueChange={setName} variant="bordered" />
          <Input label="新密碼(至少 8 碼)" type="password" value={password} onValueChange={setPassword} variant="bordered" isRequired />
          <Input label="確認密碼" type="password" value={confirm} onValueChange={setConfirm} variant="bordered" isRequired />
          {error && <p className="text-sm text-danger">{error}</p>}
          <Button type="submit" color="primary" className="w-full font-semibold" isLoading={busy}>
            儲存並進入後台
          </Button>
        </form>
      </div>
    </main>
  )
}
