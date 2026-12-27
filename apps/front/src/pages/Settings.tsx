import { useState } from 'react'
import { useSearchParams } from 'react-router-dom'
import { useMutation } from '@tanstack/react-query'
import { Button, Input, Tab, Tabs } from '@heroui/react'
import { api, apiError } from '@/lib/api'
import { useAuth } from '@/auth'
import { PageHeader } from '@/components/ui/PageHeader'
import { TwoFactorCard } from '@/components/settings/TwoFactorCard'

// 個人設定(任何登入管理員,含子管理員):變更密碼、兩步驟驗證。
export default function Settings() {
  const [params] = useSearchParams()

  return (
    <div id="settings-page">
      <PageHeader title="設定" subtitle="個人帳號設定" />
      <Tabs
        id="settings-tabs"
        aria-label="設定"
        variant="underlined"
        classNames={{ tabList: 'mb-2' }}
        defaultSelectedKey={params.get('tab') === 'security' ? 'security' : 'password'}
      >
        <Tab id="settings-tab-password" key="password" title="變更密碼">
          <ChangePassword />
        </Tab>
        <Tab id="settings-tab-security" key="security" title="帳號安全">
          <TwoFactorCard />
        </Tab>
      </Tabs>
    </div>
  )
}

function ChangePassword() {
  const { agent } = useAuth()
  const locked = !!agent?.account_locked
  const [current, setCurrent] = useState('')
  const [next, setNext] = useState('')
  const [confirm, setConfirm] = useState('')
  const [msg, setMsg] = useState<{ kind: 'ok' | 'err'; text: string } | null>(null)

  const change = useMutation({
    mutationFn: () =>
      api.put('/account/password', {
        current_password: current,
        password: next,
        password_confirmation: confirm,
      }),
    onSuccess: () => {
      setMsg({ kind: 'ok', text: '密碼已更新' })
      setCurrent('')
      setNext('')
      setConfirm('')
    },
    onError: (e) => setMsg({ kind: 'err', text: apiError(e, '變更失敗') }),
  })

  const submit = () => {
    if (next !== confirm) {
      setMsg({ kind: 'err', text: '兩次新密碼不一致' })
      return
    }
    setMsg(null)
    change.mutate()
  }

  return (
    <section id="settings-password-section" className="rounded-lg border border-border bg-bg-elevated/40 p-5">
      <div id="settings-password-title" className="mb-1 font-display text-base font-semibold text-content">變更密碼</div>
      <p id="settings-password-desc" className="mb-4 text-sm text-content-muted">變更目前登入帳號的密碼。</p>

      {locked && (
        <div
          id="settings-password-locked-notice"
          role="status"
          className="mb-4 max-w-md rounded-md border border-warning/40 bg-warning/10 p-3 text-xs text-content"
        >
          此為公開展示體驗帳號，已鎖定密碼變更以維持展示可用性。
        </div>
      )}

      <div id="settings-password-form" className="grid max-w-md gap-3">
        <Input id="settings-password-current" label="目前密碼" type="password" variant="bordered" isDisabled={locked} value={current} onValueChange={setCurrent} />
        <Input id="settings-password-next" label="新密碼(至少 8 碼)" type="password" variant="bordered" isDisabled={locked} value={next} onValueChange={setNext} />
        <Input id="settings-password-confirm" label="確認新密碼" type="password" variant="bordered" isDisabled={locked} value={confirm} onValueChange={setConfirm} />

        {msg && <p id="settings-password-msg" className={`text-sm ${msg.kind === 'ok' ? 'text-success' : 'text-danger'}`}>{msg.text}</p>}

        <div>
          <Button id="settings-password-submit" color="primary" isLoading={change.isPending} isDisabled={locked || !current || !next || !confirm} onPress={submit}>
            更新密碼
          </Button>
        </div>
      </div>
    </section>
  )
}
