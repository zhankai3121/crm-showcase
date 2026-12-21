import { useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Button, Chip, Modal, ModalBody, ModalContent, ModalFooter, ModalHeader } from '@heroui/react'
import { api } from '@/lib/api'
import { toastApiError, toastOk } from '@/lib/toast'
import { fmtDate, fmtMoney } from '@/lib/format'
import { StatusChip } from '@/components/ui/StatusChip'
import type { MockPaymentEventsResponse, MockSimulateResult, Subscription } from '@/lib/types'

type SimScenario = 'renew_success' | 'renew_failed' | 'dunning_overdue' | 'replay_last_webhook' | 'tampered_signature'

const SIM_ACTIONS: {
  key: SimScenario
  label: string
  desc: string
  color: 'primary' | 'warning' | 'danger' | 'secondary' | 'default'
}[] = [
  {
    key: 'renew_success',
    label: '模擬下期續扣成功',
    desc: '強制關帳(月費+超量) → 送簽章 recurring.paid Webhook → 帳單 paid + 假電子發票 + 復權',
    color: 'primary',
  },
  {
    key: 'renew_failed',
    label: '模擬下期扣款失敗',
    desc: '強制關帳開立 issued 帳單 → 送 recurring.failed → 進 past_due 並寄失敗提醒信',
    color: 'warning',
  },
  {
    key: 'dunning_overdue',
    label: '快轉逾期停權',
    desc: '把最舊未付帳單 issued_at 撥過寬限期並重評催繳 → 轉 suspended 並清 Redis 快照',
    color: 'danger',
  },
  {
    key: 'replay_last_webhook',
    label: '重放上次 Webhook(驗冪等)',
    desc: '原封不動再送同一筆 EventID → 驗證回傳 duplicate 且不重複入帳',
    color: 'secondary',
  },
  {
    key: 'tampered_signature',
    label: '竄改金額攻擊測試',
    desc: '簽章後篡改 TradeAmt 金額送入 Webhook → 驗證 HMAC 驗簽當場拒絕',
    color: 'default',
  },
]

export function MockPaymentModal({
  sub,
  onClose,
  onDone,
}: {
  sub: Subscription
  onClose: () => void
  onDone: () => void
}) {
  const qc = useQueryClient()
  const [lastResult, setLastResult] = useState<MockSimulateResult | null>(null)
  const [runningKey, setRunningKey] = useState<SimScenario | null>(null)

  const eventsQuery = useQuery({
    queryKey: ['mock-payment', 'events', sub.id],
    queryFn: async () =>
      (await api.get<MockPaymentEventsResponse>('/mock-payment/events', { params: { subscription_id: sub.id } })).data,
  })

  const simulate = useMutation({
    mutationFn: async (scenario: SimScenario) => {
      setRunningKey(scenario)
      return (await api.post<MockSimulateResult>(`/subscriptions/${sub.id}/mock-payment/simulate`, { scenario })).data
    },
    onSuccess: (res) => {
      setLastResult(res)
      toastOk('模擬完成', res.message)
      onDone()
      void qc.invalidateQueries({ queryKey: ['invoices'] })
      void qc.invalidateQueries({ queryKey: ['mock-payment', 'events', sub.id] })
    },
    onError: (e) => toastApiError('模擬執行失敗', e),
    onSettled: () => setRunningKey(null),
  })

  const currentSub = lastResult?.subscription ?? sub

  return (
    <Modal id="admin-mock-payment-modal" isOpen onClose={onClose} size="3xl" scrollBehavior="inside" placement="center">
      <ModalContent id="admin-mock-payment-modal-content">
        <ModalHeader id="admin-mock-payment-modal-header" className="flex items-center justify-between gap-3 font-display">
          <span>金流模擬器 · 訂閱 #{sub.id}</span>
          <Chip id="admin-mock-payment-sandbox-chip" size="sm" color="warning" variant="flat">
            SANDBOX
          </Chip>
        </ModalHeader>
        <ModalBody id="admin-mock-payment-modal-body" className="gap-4 text-sm">
          <div
            id="admin-mock-payment-sub-summary"
            className="flex flex-wrap items-center justify-between gap-3 rounded-md border border-border-soft bg-bg-elevated p-3"
          >
            <div className="space-y-0.5">
              <div className="flex items-center gap-2">
                <span id="admin-mock-payment-member-name" className="font-medium text-content">
                  {sub.member?.name ?? `會員 #${sub.member_id}`}
                </span>
                <span className="font-mono text-xs text-accent">{currentSub.plan?.code ?? `方案 #${currentSub.plan_id}`}</span>
                <StatusChip status={currentSub.status} />
                <Chip size="sm" variant="bordered" className="font-mono text-xs">
                  {currentSub.gateway}
                </Chip>
              </div>
              <div id="admin-mock-payment-period" className="font-mono text-xs text-content-muted">
                本期:{fmtDate(currentSub.current_period_start)} → {fmtDate(currentSub.current_period_end)}
              </div>
            </div>
          </div>

          <div id="admin-mock-payment-scenarios" className="grid gap-2.5 sm:grid-cols-2">
            {SIM_ACTIONS.map((item) => (
              <div
                key={item.key}
                id={`admin-mock-sim-card-${item.key}`}
                className="flex flex-col justify-between gap-2 rounded-md border border-border-soft bg-bg-elevated/60 p-3"
              >
                <div>
                  <div className="font-medium text-content">{item.label}</div>
                  <p className="mt-1 text-xs text-content-muted">{item.desc}</p>
                </div>
                <Button
                  id={`admin-mock-sim-btn-${item.key}`}
                  size="sm"
                  color={item.color}
                  variant="flat"
                  isLoading={runningKey === item.key}
                  isDisabled={simulate.isPending && runningKey !== item.key}
                  onPress={() => simulate.mutate(item.key)}
                >
                  執行
                </Button>
              </div>
            ))}
          </div>

          {lastResult && (
            <div
              id="admin-mock-payment-last-result"
              className="rounded-md border border-accent/40 bg-accent/5 p-3 text-xs space-y-1.5"
            >
              <div id="admin-mock-payment-last-message" className="font-medium text-content">
                {lastResult.message}
              </div>
              <div className="flex flex-wrap gap-3 font-mono text-content-muted">
                <span>scenario: {lastResult.scenario}</span>
                {lastResult.webhook_result && <span>webhook: {lastResult.webhook_result.status}</span>}
                {lastResult.invoice && <span>invoice: #{lastResult.invoice.id} ({lastResult.invoice.status})</span>}
                {lastResult.invoice?.einvoice_number && (
                  <span className="text-success">發票: {lastResult.invoice.einvoice_number}</span>
                )}
                {lastResult.rejected && <span className="text-success">簽章防偽: 已攔截</span>}
              </div>
            </div>
          )}

          <div id="admin-mock-payment-history" className="space-y-3 border-t border-border-soft pt-3">
            <h3 id="admin-mock-payment-history-title" className="font-display text-xs font-semibold uppercase tracking-wider text-content-faint">
              近期金流交易與 Webhook 紀錄
            </h3>
            {eventsQuery.data && eventsQuery.data.transactions.length > 0 ? (
              <div className="overflow-x-auto">
                <table id="admin-mock-payment-tx-table" className="w-full text-xs">
                  <thead>
                    <tr className="border-b border-border text-left text-content-faint">
                      <th className="pb-2 font-medium">訂單編號</th>
                      <th className="pb-2 font-medium">類型</th>
                      <th className="pb-2 text-right font-medium">金額</th>
                      <th className="pb-2 font-medium">狀態</th>
                      <th className="pb-2 font-medium">備註</th>
                    </tr>
                  </thead>
                  <tbody className="divide-y divide-border-soft">
                    {eventsQuery.data.transactions.slice(0, 8).map((tx) => (
                      <tr key={tx.id} id={`admin-mock-tx-row-${tx.id}`}>
                        <td className="py-2 font-mono">{tx.merchant_trade_no}</td>
                        <td className="py-2 font-mono text-content-muted">{tx.type}</td>
                        <td className="py-2 text-right font-mono">{fmtMoney(tx.amount, tx.currency)}</td>
                        <td className="py-2">
                          <StatusChip status={tx.status} />
                        </td>
                        <td className="py-2 text-content-muted">{tx.failure_reason ?? tx.gateway_trade_no ?? '—'}</td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
            ) : (
              <p id="admin-mock-payment-tx-empty" className="text-xs text-content-faint">
                此訂閱尚無金流交易紀錄。
              </p>
            )}

            {eventsQuery.data && eventsQuery.data.webhooks.length > 0 && (
              <div id="admin-mock-payment-webhook-list" className="space-y-1">
                <div className="text-xs text-content-faint">已處理 Webhook 事件(冪等表):</div>
                <div className="max-h-32 overflow-y-auto rounded border border-border-soft bg-bg p-2 font-mono text-[11px] text-content-muted">
                  {eventsQuery.data.webhooks.slice(0, 8).map((ev) => (
                    <div key={ev.id} id={`admin-mock-webhook-row-${ev.id}`} className="flex justify-between gap-2 py-0.5">
                      <span>
                        {ev.event_type} · {ev.event_id}
                      </span>
                      <span>{ev.status}</span>
                    </div>
                  ))}
                </div>
              </div>
            )}
          </div>
        </ModalBody>
        <ModalFooter id="admin-mock-payment-modal-footer">
          <Button id="admin-mock-payment-close-btn" variant="flat" onPress={onClose}>
            關閉
          </Button>
        </ModalFooter>
      </ModalContent>
    </Modal>
  )
}
