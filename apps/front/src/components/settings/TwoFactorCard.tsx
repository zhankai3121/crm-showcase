import { useEffect, useRef, useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Button, Input } from '@heroui/react'
import QRCode from 'qrcode'
import { api, apiError } from '@/lib/api'
import { toastOk } from '@/lib/toast'
import { useAuth, type Agent } from '@/auth'

interface Status {
  enabled: boolean
  global_enabled: boolean
  confirmed_at: string | null
  recovery_codes_left: number
}

/**
 * 兩步驟驗證(TOTP)。三段式:未啟用 → 掃碼待確認 → 已啟用。
 *
 * secret 與備援碼都只從後端回一次(之後任何回應都不再帶),所以這裡拿到就要顯示完,
 * 使用者關掉就沒了——UI 上必須講清楚這件事。
 */
export function TwoFactorCard() {
  const qc = useQueryClient()
  const { agent, applySession } = useAuth()
  const locked = !!agent?.account_locked
  // 啟用 / 停用後重拿一次自己的 profile:two_factor_enabled 變了,強制 2FA 的導轉要跟著解除 / 生效。
  const refreshProfile = () =>
    api
      .get<{ agent: Agent }>('/me')
      .then((r) => applySession(r.data.agent))
      .catch(() => {})
  const [setup, setSetup] = useState<{ secret: string; otpauth_uri: string } | null>(null)
  const [code, setCode] = useState('')
  const [recoveryCodes, setRecoveryCodes] = useState<string[] | null>(null)
  const [disablePassword, setDisablePassword] = useState('')
  const [err, setErr] = useState('')
  const canvas = useRef<HTMLCanvasElement>(null)

  const status = useQuery({
    queryKey: ['2fa'],
    queryFn: async () => (await api.get<Status>('/account/2fa')).data,
  })

  useEffect(() => {
    if (setup && canvas.current) {
      void QRCode.toCanvas(canvas.current, setup.otpauth_uri, { width: 180, margin: 1 })
    }
  }, [setup])

  const start = useMutation({
    mutationFn: async () => (await api.post<{ secret: string; otpauth_uri: string }>('/account/2fa')).data,
    onSuccess: (data) => {
      setErr('')
      setSetup(data)
    },
    onError: (e) => setErr(apiError(e, '無法開始啟用')),
  })

  const confirm = useMutation({
    mutationFn: async () => (await api.put<{ recovery_codes: string[] }>('/account/2fa', { code })).data,
    onSuccess: (data) => {
      setErr('')
      setSetup(null)
      setCode('')
      setRecoveryCodes(data.recovery_codes)
      toastOk('兩步驟驗證已啟用', '下次登入會要求輸入驗證碼')
      void qc.invalidateQueries({ queryKey: ['2fa'] })
      void refreshProfile()
    },
    onError: (e) => setErr(apiError(e, '驗證碼不正確')),
  })

  const disable = useMutation({
    mutationFn: () => api.delete('/account/2fa', { data: { password: disablePassword, code } }),
    onSuccess: () => {
      setErr('')
      setCode('')
      setDisablePassword('')
      toastOk('兩步驟驗證已停用')
      void qc.invalidateQueries({ queryKey: ['2fa'] })
      void refreshProfile()
    },
    onError: (e) => setErr(apiError(e, '停用失敗')),
  })

  const enabled = status.data?.enabled ?? false
  const globalEnabled = status.data?.global_enabled ?? true

  return (
    <section id="two-factor-card" className="rounded-lg border border-border bg-bg-elevated/40 p-5">
      <h2 id="two-factor-title" className="font-display text-base font-semibold text-content">兩步驟驗證</h2>
      <p id="two-factor-desc" className="mt-1 text-sm text-content-muted">
        {enabled
          ? `已啟用${status.data ? `,剩餘 ${status.data.recovery_codes_left} 組備援碼` : ''}。`
          : '密碼被猜到或外洩時,這是最後一道門。啟用後登入需要驗證器 App 上的 6 位數碼。'}
      </p>

      {status.data && !globalEnabled && (
        <div
          id="two-factor-global-disabled-notice"
          role="status"
          className="mt-3 rounded-md border border-border-soft bg-surface px-3 py-2 text-xs text-content-muted"
        >
          目前全站後台 2FA 登入驗證為關閉狀態，登入時不會要求輸入驗證碼；您仍可預先綁定或管理驗證器，待主管理員於「系統 → 安全設定」開啟後即生效。
        </div>
      )}

      {recoveryCodes && (
        <div className="mt-4 rounded-md border border-warning/40 bg-warning/10 p-4">
          <div className="text-sm font-semibold text-content">備援碼(只會顯示這一次)</div>
          <p className="mt-1 text-xs text-content-muted">
            手機不在身邊時用它登入,每組只能用一次。請存到密碼管理員裡。
          </p>
          <div className="mt-3 grid grid-cols-2 gap-1 font-mono text-sm text-content">
            {recoveryCodes.map((c) => (
              <span key={c}>{c}</span>
            ))}
          </div>
          <Button size="sm" variant="flat" className="mt-3" onPress={() => setRecoveryCodes(null)}>
            我已保存
          </Button>
        </div>
      )}

      {locked && (
        <div
          id="two-factor-locked-notice"
          role="status"
          className="mt-3 rounded-md border border-warning/40 bg-warning/10 p-3 text-xs text-content"
        >
          此為公開展示體驗帳號，已鎖定兩步驟驗證設定以維持展示可用性。
        </div>
      )}

      {!locked && !enabled && !setup && (
        <Button id="two-factor-enable-btn" color="primary" className="mt-4" isLoading={start.isPending} onPress={() => start.mutate()}>
          啟用兩步驟驗證
        </Button>
      )}

      {!locked && !enabled && setup && (
        <div className="mt-4 space-y-3">
          <p className="text-sm text-content-muted">用驗證器 App 掃描,再輸入畫面上的 6 位數碼完成啟用。</p>
          <canvas ref={canvas} className="rounded bg-white p-2" />
          <div className="font-mono text-xs text-content-faint">手動輸入:{setup.secret}</div>
          <div className="flex items-end gap-2">
            <Input
              label="驗證碼"
              value={code}
              onValueChange={setCode}
              variant="bordered"
              className="max-w-[10rem]"
              inputMode="numeric"
            />
            <Button color="primary" isLoading={confirm.isPending} onPress={() => confirm.mutate()}>
              確認啟用
            </Button>
            <Button variant="light" onPress={() => setSetup(null)}>
              取消
            </Button>
          </div>
        </div>
      )}

      {!locked && enabled && (
        <div className="mt-4 space-y-3">
          <div className="flex flex-wrap items-end gap-2">
            <Input
              label="目前密碼"
              type="password"
              value={disablePassword}
              onValueChange={setDisablePassword}
              variant="bordered"
              className="max-w-[14rem]"
            />
            <Input
              label="驗證碼 / 備援碼"
              value={code}
              onValueChange={setCode}
              variant="bordered"
              className="max-w-[12rem]"
            />
            <Button color="danger" variant="flat" isLoading={disable.isPending} onPress={() => disable.mutate()}>
              停用
            </Button>
          </div>
          <p className="text-xs text-content-faint">停用需要密碼加一組有效驗證碼——只有密碼不夠。</p>
        </div>
      )}

      {err && <p className="mt-3 text-sm text-danger">{err}</p>}
    </section>
  )
}
