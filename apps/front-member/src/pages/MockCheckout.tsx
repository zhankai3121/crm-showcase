import { useRef, useState } from 'react'
import { Link, useParams } from 'react-router-dom'
import { Button, Checkbox, Chip } from '@heroui/react'
import { useGSAP } from '@gsap/react'
import gsap from 'gsap'
import { Card, ErrorState, Loading, StatusChip } from '@/components/bits'
import { apiError } from '@/lib/api'
import { toastApiError, toastFail, toastOk } from '@/lib/toast'
import {
  fetchMockTransaction,
  fmtMoney,
  submitMockTransaction,
  useApi,
  type MockScenarioOption,
  type MockSubmitResult,
} from '@/lib/self'

export default function MockCheckout() {
  const { merchantTradeNo = '' } = useParams<{ merchantTradeNo: string }>()
  const root = useRef<HTMLDivElement>(null)
  const { data, loading, error, reload } = useApi(() => fetchMockTransaction(merchantTradeNo), [merchantTradeNo])

  const [scenario, setScenario] = useState<MockScenarioOption['key']>('success')
  const [selectedCardIdx, setSelectedCardIdx] = useState(0)
  const [simulateDuplicate, setSimulateDuplicate] = useState(false)
  const [submitting, setSubmitting] = useState(false)
  const [result, setResult] = useState<MockSubmitResult | null>(null)
  const [showCheckoutFields, setShowCheckoutFields] = useState(false)
  const [showWebhookPayload, setShowWebhookPayload] = useState(false)
  const [copiedKey, setCopiedKey] = useState(false)

  useGSAP(
    () => {
      if (data) {
        gsap.from('.card', { y: 16, autoAlpha: 0, duration: 0.35, ease: 'power3.out', stagger: 0.06 })
      }
    },
    { scope: root, dependencies: [data] },
  )

  if (loading) return <Loading />
  if (error) return <ErrorState message={apiError(error, '找不到此結帳單或假金流尚未啟用')} />
  if (!data) return null

  const { transaction: tx, checkout, scenarios, test_cards: testCards = [] } = data
  const isPending = tx.status === 'pending' && result === null
  const activeCard = testCards[selectedCardIdx] ?? testCards[0]

  const handleSubmit = async () => {
    setSubmitting(true)
    try {
      const res = await submitMockTransaction(tx.merchant_trade_no, {
        scenario,
        simulate_duplicate_webhook: simulateDuplicate,
        checkout_fields: checkout.fields,
        card_brand: activeCard?.brand,
        card_last4: activeCard?.last4,
        card_exp: activeCard?.exp,
      })
      setResult(res)
      if (res.transaction.status === 'paid') {
        toastOk('模擬付款成功', res.webhook_result.message)
      } else {
        toastFail('模擬付款未完成', res.webhook_result.message)
      }
      reload()
    } catch (err) {
      toastApiError('模擬結帳執行失敗', err)
    } finally {
      setSubmitting(false)
    }
  }

  return (
    <div id="mock-checkout-page" ref={root} className="mx-auto max-w-3xl space-y-6">
      <div id="mock-checkout-header" className="flex flex-wrap items-center justify-between gap-3">
        <div>
          <div className="flex items-center gap-2">
            <h1 id="mock-checkout-title" className="font-display text-2xl font-bold text-content">
              模擬金流收銀台
            </h1>
            <Chip id="mock-checkout-sandbox-badge" size="sm" color="warning" variant="flat">
              SANDBOX · HMAC-SHA256
            </Chip>
          </div>
          <p id="mock-checkout-subtitle" className="mt-1 text-sm text-content-muted">
            仿綠界 / 藍新簽章結帳與 Server-to-Server Webhook 回調流程(不會產生真實扣款)。
          </p>
        </div>
        <StatusChip status={result?.transaction.status ?? tx.status} />
      </div>

      <Card id="mock-checkout-order-card" title="訂單資訊">
        <dl id="mock-checkout-order-details" className="grid gap-3 text-sm sm:grid-cols-2">
          <div>
            <dt className="text-xs text-content-faint">商戶訂單編號 (MerchantTradeNo)</dt>
            <dd id="mock-checkout-trade-no" className="mt-0.5 font-mono font-medium text-content">
              {tx.merchant_trade_no}
            </dd>
          </div>
          <div>
            <dt className="text-xs text-content-faint">交易類型</dt>
            <dd id="mock-checkout-tx-type" className="mt-0.5 font-mono text-content">
              {tx.type === 'subscribe'
                ? '訂閱方案開通'
                : tx.type === 'upgrade'
                  ? '期中升級補差額 (Proration)'
                  : tx.type === 'card_update'
                    ? '更換定期定額付款卡片 ($0 授權)'
                    : tx.type === 'invoice_pay'
                      ? `補繳帳單 #${tx.invoice_id}`
                      : tx.type}
            </dd>
          </div>
          <div>
            <dt className="text-xs text-content-faint">品項說明</dt>
            <dd id="mock-checkout-desc" className="mt-0.5 text-content">
              {checkout.fields.TradeDesc}
            </dd>
          </div>
          <div>
            <dt className="text-xs text-content-faint">應付金額</dt>
            <dd id="mock-checkout-amount" className="mt-0.5 font-display text-xl font-bold text-accent">
              {fmtMoney(tx.amount, tx.currency)}
            </dd>
          </div>
        </dl>

        <div className="mt-4 border-t border-border-soft pt-3">
          <button
            id="mock-checkout-toggle-fields-btn"
            type="button"
            className="text-xs font-medium text-accent hover:underline"
            onClick={() => setShowCheckoutFields((v) => !v)}
          >
            {showCheckoutFields ? '隱藏簽章表單參數 ▲' : '檢視送往收銀台的 CheckMacValue 簽章參數 ▼'}
          </button>
          {showCheckoutFields && (
            <pre
              id="mock-checkout-fields-json"
              className="mt-2 overflow-x-auto rounded-md border border-border-soft bg-bg p-3 font-mono text-xs text-content-muted"
            >
              {JSON.stringify(checkout.fields, null, 2)}
            </pre>
          )}
        </div>
      </Card>

      {isPending ? (
        <Card id="mock-checkout-scenario-card" title="選擇要模擬的刷卡結果">
          <div id="mock-checkout-scenario-list" className="space-y-2.5" role="radiogroup" aria-label="模擬刷卡情境">
            {scenarios.map((s) => {
              const selected = scenario === s.key
              return (
                <label
                  key={s.key}
                  id={`mock-checkout-scenario-option-${s.key}`}
                  htmlFor={`mock-checkout-radio-${s.key}`}
                  className={`flex cursor-pointer items-center justify-between rounded-md border px-4 py-3 text-sm transition-colors ${
                    selected
                      ? 'border-accent bg-accent/10 text-content'
                      : 'border-border-soft bg-surface hover:border-border text-content-muted'
                  }`}
                >
                  <div className="flex items-center gap-3">
                    <input
                      id={`mock-checkout-radio-${s.key}`}
                      type="radio"
                      name="mock-scenario"
                      value={s.key}
                      checked={selected}
                      onChange={() => setScenario(s.key)}
                      className="accent-current"
                    />
                    <span className="font-medium">{s.label}</span>
                  </div>
                  <Chip
                    size="sm"
                    variant="flat"
                    color={s.kind === 'success' ? 'success' : s.kind === 'danger' ? 'danger' : 'default'}
                  >
                    {s.key}
                  </Chip>
                </label>
              )
            })}
          </div>

          {testCards.length > 0 && (
            <div id="mock-checkout-card-picker" className="mt-4 border-t border-border-soft pt-4">
              <div className="mb-2 text-xs font-medium text-content-muted">選擇模擬測試信用卡(會寫入訂閱綁定卡號末四碼)</div>
              <div className="flex flex-wrap gap-2">
                {testCards.map((c, idx) => (
                  <Button
                    key={c.last4}
                    id={`mock-checkout-card-btn-${c.last4}`}
                    size="sm"
                    variant={idx === selectedCardIdx ? 'solid' : 'bordered'}
                    color={idx === selectedCardIdx ? 'primary' : 'default'}
                    onPress={() => setSelectedCardIdx(idx)}
                  >
                    {c.label}
                  </Button>
                ))}
              </div>
            </div>
          )}

          <div id="mock-checkout-options" className="mt-4 border-t border-border-soft pt-4">
            <Checkbox
              id="mock-checkout-duplicate-checkbox"
              size="sm"
              isSelected={simulateDuplicate}
              onValueChange={setSimulateDuplicate}
            >
              <span className="text-xs text-content-muted">
                同時模擬「重複送出同一筆 Webhook」(驗證後端 `payment_webhook_events` 冪等防重扣)
              </span>
            </Checkbox>
          </div>

          <div id="mock-checkout-actions" className="mt-6 flex flex-wrap items-center justify-end gap-3">
            <Button
              id="mock-checkout-back-btn"
              as={Link}
              to={tx.type === 'invoice_pay' ? '/invoices' : '/plans'}
              variant="bordered"
            >
              返回
            </Button>
            <Button
              id="mock-checkout-submit-btn"
              color={scenario === 'success' ? 'primary' : 'warning'}
              isLoading={submitting}
              onPress={() => void handleSubmit()}
            >
              送出模擬結帳並觸發 Webhook
            </Button>
          </div>
        </Card>
      ) : (
        <Card id="mock-checkout-result-card" title="交易與 Webhook 回調結果">
          <div id="mock-checkout-result-summary" className="space-y-3 text-sm">
            <div className="flex flex-wrap items-center gap-2">
              <StatusChip status={result?.transaction.status ?? tx.status} />
              <span id="mock-checkout-result-message" className="font-medium text-content">
                {result?.webhook_result.message ??
                  (tx.status === 'paid' ? '此筆交易已完成付款並入帳。' : `交易未完成(${tx.failure_reason ?? tx.status})。`)}
              </span>
            </div>

            {result && (
              <dl id="mock-checkout-webhook-meta" className="grid gap-3 rounded-md border border-border-soft bg-bg p-4 text-xs sm:grid-cols-2">
                <div>
                  <dt className="text-content-faint">Webhook Event ID</dt>
                  <dd id="mock-checkout-event-id" className="mt-0.5 font-mono text-content">
                    {result.webhook_result.event_id}
                  </dd>
                </div>
                <div>
                  <dt className="text-content-faint">處理狀態</dt>
                  <dd id="mock-checkout-webhook-status" className="mt-0.5 font-mono text-content">
                    {result.webhook_result.status} ({result.webhook_result.event_type})
                  </dd>
                </div>
                {result.webhook_result.invoice_id && (
                  <div>
                    <dt className="text-content-faint">對應帳單</dt>
                    <dd id="mock-checkout-invoice-id" className="mt-0.5 font-mono text-content">
                      #{result.webhook_result.invoice_id}
                    </dd>
                  </div>
                )}
                {result.webhook_result.einvoice_number && (
                  <div>
                    <dt className="text-content-faint">自動開立假電子發票</dt>
                    <dd id="mock-checkout-einvoice" className="mt-0.5 font-mono font-semibold text-success">
                      {result.webhook_result.einvoice_number}
                    </dd>
                  </div>
                )}
                {result.duplicate_replay_result && (
                  <div className="sm:col-span-2">
                    <dt className="text-content-faint">第二次重送同一 EventID 驗證結果</dt>
                    <dd id="mock-checkout-duplicate-result" className="mt-0.5 font-mono text-success">
                      {result.duplicate_replay_result.status} — {result.duplicate_replay_result.message}
                    </dd>
                  </div>
                )}
              </dl>
            )}

            {result?.auto_issued_api_key && (
              <div
                id="mock-checkout-auto-api-key-box"
                className="rounded-md border border-success/40 bg-success/10 p-4 space-y-2"
              >
                <div className="font-display text-sm font-semibold text-success">
                  已自動為您發行第一把 API 金鑰(明文只顯示這一次)
                </div>
                <p className="text-xs text-content-muted">{result.auto_issued_api_key.warning}</p>
                <div className="flex flex-wrap items-center justify-between gap-2 rounded bg-bg px-3 py-2 font-mono text-xs text-content">
                  <span id="mock-checkout-auto-api-key-plaintext" className="break-all">
                    {result.auto_issued_api_key.plaintext}
                  </span>
                  <Button
                    id="mock-checkout-copy-api-key-btn"
                    size="sm"
                    color="primary"
                    variant="flat"
                    onPress={() => {
                      void navigator.clipboard.writeText(result.auto_issued_api_key?.plaintext ?? '')
                      setCopiedKey(true)
                      toastOk('已複製 API 金鑰')
                    }}
                  >
                    {copiedKey ? '已複製' : '複製金鑰'}
                  </Button>
                </div>
              </div>
            )}

            {result && (
              <div>
                <button
                  id="mock-checkout-toggle-webhook-btn"
                  type="button"
                  className="text-xs font-medium text-accent hover:underline"
                  onClick={() => setShowWebhookPayload((v) => !v)}
                >
                  {showWebhookPayload ? '隱藏 Webhook 簽章封包 ▲' : '檢視實際送出的 Webhook 簽章封包 ▼'}
                </button>
                {showWebhookPayload && (
                  <pre
                    id="mock-checkout-webhook-json"
                    className="mt-2 overflow-x-auto rounded-md border border-border-soft bg-bg p-3 font-mono text-xs text-content-muted"
                  >
                    {JSON.stringify(result.webhook_payload, null, 2)}
                  </pre>
                )}
              </div>
            )}

            <div id="mock-checkout-result-actions" className="flex flex-wrap gap-3 pt-2">
              <Button id="mock-checkout-goto-overview-btn" as={Link} to="/" color="primary">
                返回總覽
              </Button>
              <Button id="mock-checkout-goto-invoices-btn" as={Link} to="/invoices" variant="bordered">
                查看帳單與發票
              </Button>
              <Button id="mock-checkout-goto-plans-btn" as={Link} to="/plans" variant="flat">
                回到方案頁
              </Button>
            </div>
          </div>
        </Card>
      )}
    </div>
  )
}
