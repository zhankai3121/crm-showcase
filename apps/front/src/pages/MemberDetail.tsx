import { useState, type ReactNode } from 'react'
import { Link, useParams } from 'react-router-dom'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import {
  Button,
  Modal,
  ModalBody,
  ModalContent,
  ModalFooter,
  ModalHeader,
  Progress,
  Select,
  SelectItem,
  Snippet,
} from '@heroui/react'
import { api, apiError } from '@/lib/api'
import { toastApiError, toastOk } from '@/lib/toast'
import { useConfirm } from '@/components/ui/ConfirmDialog'
import type { MemberDetail as MD } from '@/lib/types'
import { PageHeader } from '@/components/ui/PageHeader'
import { QueryState } from '@/components/ui/QueryState'
import { StatusChip } from '@/components/ui/StatusChip'
import { fmtDate, fmtMoney, fmtNum, fmtRelative } from '@/lib/format'

const STATUSES = ['lead', 'active', 'suspended', 'churned']

function Panel({ title, children }: { title: string; children: ReactNode }) {
  return (
    <section className="rounded-lg border border-border bg-surface p-5">
      <h2 className="mb-4 font-display text-sm font-semibold uppercase tracking-wide text-content-muted">{title}</h2>
      {children}
    </section>
  )
}

export default function MemberDetail() {
  const { id } = useParams()
  const qc = useQueryClient()

  const { data, isLoading, error } = useQuery({
    queryKey: ['member', id],
    queryFn: async () => (await api.get<MD>(`/members/${id}`)).data,
  })

  const { confirm, dialog } = useConfirm()

  const changeStatus = useMutation({
    mutationFn: (status: string) => api.patch(`/members/${id}/status`, { status }),
    onSuccess: (_r, status) => {
      qc.invalidateQueries({ queryKey: ['member', id] })
      toastOk(
        `狀態已改為 ${status}`,
        status === 'suspended' ? '此客戶的 API 呼叫會立刻被拒絕。' : undefined,
      )
    },
    onError: (e) => toastApiError('狀態變更失敗', e),
  })

  // 停權會立刻切斷對方的服務 → 先問過再送。其他狀態改錯了改回來就好,不擋。
  const askChangeStatus = async (status: string) => {
    if (status === 'suspended') {
      const ok = await confirm({
        title: '停權客戶',
        body: (
          <>
            「{data?.member.name}」的所有 API 金鑰會<strong>立刻</strong>停止服務(402/403),
            會員自助前端也無法登入。改回 active 即可恢復。
          </>
        ),
        confirmLabel: '停權',
      })
      if (!ok) return
    }
    changeStatus.mutate(status)
  }

  const [tempPassword, setTempPassword] = useState<string | null>(null)
  const [resetError, setResetError] = useState('')
  const resetPassword = useMutation({
    mutationFn: () => api.post<{ password: string }>(`/members/${id}/reset-password`),
    onSuccess: (r) => {
      setTempPassword(r.data.password)
      setResetError('')
      qc.invalidateQueries({ queryKey: ['member', id] })
    },
    onError: (e) => setResetError(apiError(e, '重置失敗')),
  })

  // 重置密碼會讓對方目前的密碼立刻失效 → 二次確認。
  const askResetPassword = async () => {
    const ok = await confirm({
      title: '重置會員登入密碼',
      body: (
        <>
          會產生一組臨時密碼並<strong>立刻作廢「{data?.member.name}」目前的密碼</strong>,
          對方下次登入必須自行重設。臨時密碼只會顯示一次。
        </>
      ),
      confirmLabel: '重置密碼',
    })
    if (ok) resetPassword.mutate()
  }

  return (
    <div>
      <PageHeader
        title={data?.member.name ?? '客戶'}
        subtitle={data?.member.email}
        actions={
          <Link to="/members">
            <Button variant="flat">← 返回</Button>
          </Link>
        }
      />

      <QueryState isLoading={isLoading} error={error}>
        {data && (
          <div className="grid gap-4 lg:grid-cols-3">
            <div className="space-y-4 lg:col-span-1">
              <Panel title="基本資料">
                <dl className="space-y-2 text-sm">
                  <Row k="狀態" v={<StatusChip status={data.member.status} />} />
                  <Row k="公司" v={data.member.company ?? '—'} />
                  <Row k="發票" v={data.member.invoice_type} />
                  <Row k="統編" v={data.member.tax_id ?? '—'} />
                  <Row k="標籤" v={data.member.tags?.join(', ') || '—'} />
                </dl>
                <div className="mt-4">
                  <Select
                    label="變更狀態"
                    size="sm"
                    variant="bordered"
                    selectedKeys={[data.member.status]}
                    onChange={(e) => e.target.value && void askChangeStatus(e.target.value)}
                    isLoading={changeStatus.isPending}
                  >
                    {STATUSES.map((s) => (
                      <SelectItem key={s}>{s}</SelectItem>
                    ))}
                  </Select>
                </div>
                <div className="mt-4 border-t border-border-soft pt-4">
                  <Button
                    size="sm"
                    variant="flat"
                    color="warning"
                    className="w-full"
                    isLoading={resetPassword.isPending}
                    onPress={() => void askResetPassword()}
                  >
                    重置會員登入密碼
                  </Button>
                  <p className="mt-2 text-xs text-content-faint">
                    產生臨時密碼,會員下次登入須自行重設。
                  </p>
                  {resetError && <p className="mt-2 text-xs text-danger">{resetError}</p>}
                </div>
              </Panel>

              <Panel title="活動紀錄">
                {data.activities.length === 0 ? (
                  <p className="text-sm text-content-faint">尚無活動</p>
                ) : (
                  <ul className="space-y-3">
                    {data.activities.map((a) => (
                      <li key={a.id} className="border-l-2 border-border pl-3">
                        <div className="text-sm text-content">{a.summary}</div>
                        <div className="font-mono text-xs text-content-faint">
                          {a.type} · {fmtRelative(a.created_at)} {a.actor ? `· ${a.actor.name}` : ''}
                        </div>
                      </li>
                    ))}
                  </ul>
                )}
              </Panel>
            </div>

            <div className="space-y-4 lg:col-span-2">
              <Panel title="本期用量 vs 配額">
                {data.usage.length === 0 ? (
                  <p className="text-sm text-content-faint">無 active 訂閱 / 配額</p>
                ) : (
                  <div className="space-y-4">
                    {data.usage.map((u) => {
                      const pct = u.included_quota ? Math.min(100, (u.used / u.included_quota) * 100) : 0
                      return (
                        <div key={u.feature}>
                          <div className="mb-1 flex justify-between text-sm">
                            <span className="font-mono text-accent">{u.feature}</span>
                            <span className="font-mono text-content-muted">
                              {fmtNum(u.used)} / {u.included_quota ? fmtNum(u.included_quota) : '∞'} {u.unit}
                              {u.overage_allowed ? '' : ' · 硬上限'}
                            </span>
                          </div>
                          {u.included_quota ? (
                            <Progress
                              aria-label={u.feature}
                              value={pct}
                              size="sm"
                              color={pct >= 100 ? 'danger' : pct >= 80 ? 'warning' : 'primary'}
                            />
                          ) : null}
                        </div>
                      )
                    })}
                  </div>
                )}
              </Panel>

              <Panel title="訂閱">
                {data.subscriptions.length === 0 ? (
                  <p className="text-sm text-content-faint">尚無訂閱</p>
                ) : (
                  <ul className="space-y-2">
                    {data.subscriptions.map((s) => (
                      <li key={s.id} className="flex items-center justify-between rounded-md border border-border-soft bg-bg-elevated px-4 py-2 text-sm">
                        <span className="text-content">{s.plan?.name ?? `方案 #${s.plan_id}`}</span>
                        <span className="flex items-center gap-3">
                          <span className="font-mono text-xs text-content-faint">
                            {fmtDate(s.current_period_start)} → {fmtDate(s.current_period_end)}
                          </span>
                          <StatusChip status={s.status} />
                        </span>
                      </li>
                    ))}
                  </ul>
                )}
              </Panel>

              <div className="grid gap-4 sm:grid-cols-2">
                <Panel title="API Keys">
                  {data.api_keys.length === 0 ? (
                    <p className="text-sm text-content-faint">尚無金鑰</p>
                  ) : (
                    <ul className="space-y-2 text-sm">
                      {data.api_keys.map((k) => (
                        <li key={k.id} className="flex items-center justify-between">
                          <span className="font-mono text-xs text-content">{k.key_prefix}…</span>
                          <StatusChip status={k.status} />
                        </li>
                      ))}
                    </ul>
                  )}
                </Panel>

                <Panel title="帳單">
                  {data.invoices.length === 0 ? (
                    <p className="text-sm text-content-faint">尚無帳單</p>
                  ) : (
                    <ul className="space-y-2 text-sm">
                      {data.invoices.map((inv) => (
                        <li key={inv.id} className="flex items-center justify-between">
                          <span className="font-mono text-xs text-content-muted">{fmtDate(inv.period_start)}</span>
                          <span className="flex items-center gap-2">
                            <span className="font-mono">{fmtMoney(inv.total_amount, inv.currency)}</span>
                            <StatusChip status={inv.status} />
                          </span>
                        </li>
                      ))}
                    </ul>
                  )}
                </Panel>
              </div>
            </div>
          </div>
        )}
      </QueryState>

      <Modal isOpen={!!tempPassword} onClose={() => setTempPassword(null)} placement="center">
        <ModalContent>
          <ModalHeader className="font-display text-warning">⚠️ 臨時密碼只顯示這一次</ModalHeader>
          <ModalBody>
            <p className="text-sm text-content-muted">
              複製後轉交給會員。會員下次登入須自行重設密碼;舊登入已失效。
            </p>
            <Snippet hideSymbol variant="bordered" className="font-mono">
              {tempPassword ?? ''}
            </Snippet>
          </ModalBody>
          <ModalFooter>
            <Button color="primary" onPress={() => setTempPassword(null)}>
              我已複製
            </Button>
          </ModalFooter>
        </ModalContent>
      </Modal>

      {dialog}
    </div>
  )
}

function Row({ k, v }: { k: string; v: ReactNode }) {
  return (
    <div className="flex items-center justify-between gap-3">
      <dt className="text-content-faint">{k}</dt>
      <dd className="text-content">{v}</dd>
    </div>
  )
}
