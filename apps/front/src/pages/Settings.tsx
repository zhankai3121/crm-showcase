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
  const { agent } = useAuth()
  const [params] = useSearchParams()
  const mustEnroll = !!agent?.two_factor_required && !agent.two_factor_enabled

  return (
    <div>
      <PageHeader title="設定" subtitle="個人帳號設定" />
      {mustEnroll && (
        <div role="alert" className="mb-4 rounded-md border border-warning/40 bg-warning/10 p-3 text-sm text-content">
          你的角色必須啟用<strong>兩步驟驗證</strong>才能使用後台。請在下方「帳號安全」完成設定。
        </div>
      )}
      <Tabs
        aria-label="設定"
        variant="underlined"
        classNames={{ tabList: 'mb-2' }}
        defaultSelectedKey={mustEnroll || params.get('tab') === 'security' ? 'security' : 'password'}
      >
        <Tab key="password" title="變更密碼">
          <ChangePassword />
        </Tab>
        <Tab key="security" title="帳號安全">
          <TwoFactorCard />
        </Tab>
      </Tabs>
    </div>
  )
}

function ChangePassword() {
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
    <section className="rounded-lg border border-border bg-bg-elevated/40 p-5">
      <div className="mb-1 font-display text-base font-semibold text-content">變更密碼</div>
      <p className="mb-4 text-sm text-content-muted">變更目前登入帳號的密碼。</p>

      <div className="grid max-w-md gap-3">
        <Input label="目前密碼" type="password" variant="bordered" value={current} onValueChange={setCurrent} />
        <Input label="新密碼(至少 8 碼)" type="password" variant="bordered" value={next} onValueChange={setNext} />
        <Input label="確認新密碼" type="password" variant="bordered" value={confirm} onValueChange={setConfirm} />

        {msg && <p className={`text-sm ${msg.kind === 'ok' ? 'text-success' : 'text-danger'}`}>{msg.text}</p>}

        <div>
          <Button color="primary" isLoading={change.isPending} isDisabled={!current || !next || !confirm} onPress={submit}>
            更新密碼
          </Button>
        </div>
      </div>
    </section>
  )
}
