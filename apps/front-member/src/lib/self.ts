import { useCallback, useEffect, useState } from 'react'
import { api } from '@/lib/api'

// 會員自助 API 型別(對應 dbap SelfServiceController)。

export interface PlanQuota {
  feature_code: string | null
  feature_name: string | null
  feature_description?: string | null
  unit: string | null
  included_quota: number | null
  overage_allowed: boolean
  overage_unit_price: string | null
  overage_block_size: number
  overage_cap: number | null
  rate_limit_per_min: number | null
}

export interface Plan {
  id: number
  code: string
  name: string
  description?: string | null
  price_monthly: string
  currency: string
  quotas?: PlanQuota[]
}

export interface MemberPlansResponse {
  mock_payment_enabled: boolean
  plans: Plan[]
}

export interface PaymentTransaction {
  id: number
  merchant_trade_no: string
  gateway: string
  type: 'subscribe' | 'invoice_pay' | 'recurring' | 'upgrade' | 'card_update'
  status: 'pending' | 'paid' | 'failed' | 'canceled'
  plan_id: number | null
  subscription_id: number | null
  invoice_id: number | null
  amount: string
  currency: string
  gateway_trade_no: string | null
  failure_reason: string | null
  paid_at: string | null
  created_at: string
  plan?: Plan | null
  invoice?: Invoice | null
}

export interface CheckoutPayload {
  gateway: string
  method: string
  action_url: string
  fields: Record<string, string>
}

export interface CheckoutCreated {
  transaction: PaymentTransaction
  checkout: CheckoutPayload
}

export interface MockScenarioOption {
  key: 'success' | 'declined' | 'insufficient_funds' | 'three_ds_failed' | 'cancel'
  label: string
  kind: 'success' | 'danger' | 'neutral'
}

export interface MockTestCard {
  brand: string
  last4: string
  exp: string
  label: string
}

export interface MockCheckoutDetail {
  transaction: PaymentTransaction
  checkout: CheckoutPayload
  scenarios: MockScenarioOption[]
  test_cards?: MockTestCard[]
}

export interface WebhookProcessResult {
  status: 'processed' | 'duplicate'
  event_id: string
  event_type: string
  transaction_id: number | null
  subscription_id: number | null
  invoice_id: number | null
  einvoice_number: string | null
  message: string
}

export interface MockSubmitResult {
  transaction: PaymentTransaction
  webhook_result: WebhookProcessResult
  duplicate_replay_result: WebhookProcessResult | null
  webhook_payload: Record<string, string>
  auto_issued_api_key?: IssuedApiKey | null
}

export interface PlanChangePreview {
  mode: 'new' | 'upgrade' | 'downgrade' | 'same'
  amount: string
  credit_amount?: string
  new_period_cost?: string
  next_period_price?: string
  remaining_days?: number
  total_days?: number
  currency: string
  effective_at: string
}

export interface BillingProfile {
  company: string | null
  invoice_type: 'b2c' | 'b2b'
  tax_id: string | null
  carrier_type: 'none' | 'mobile' | 'natural_person' | 'donate'
  carrier_code: string | null
}

export interface Subscription {
  id: number
  status: string
  current_period_start: string | null
  current_period_end: string | null
  canceled_at?: string | null
  cancel_at_period_end?: boolean
  card_brand?: string | null
  card_last4?: string | null
  card_exp?: string | null
  plan: Plan | null
  scheduled_plan?: Plan | null
}

export interface UsageRow {
  feature: string
  unit: string
  used: number
  included_quota: number | null
  overage_cap: number | null
  overage_allowed: boolean
  /** 目前已回報用量下的可計費超量單位(已夾上限)。 */
  overage_units: number
  overage_unit_price: string | null
  overage_block_size: number
  /** 本期預估超量費(字串金額,與關帳同一公式);實際以帳單為準。 */
  estimated_overage_amount: string
  currency: string
}

export interface Invoice {
  id: number
  period_start: string
  period_end: string
  flat_amount: string
  overage_amount: string
  total_amount: string
  refunded_amount?: string
  currency: string
  status: string
  einvoice_number: string | null
  einvoice_status?: 'none' | 'issued' | 'voided' | 'credited'
  einvoice_allowance_number?: string | null
  issued_at: string | null
  refunded_at?: string | null
  refund_reason?: string | null
}

export interface ApiKey {
  id: number
  subscription_id: number
  name: string
  key_prefix: string
  status: string
  last_used_at: string | null
  /** 到期時間(null = 不過期)。輪換後的舊金鑰會帶這個值。 */
  expires_at: string | null
  created_at: string
}

/** 發行後唯一一次拿得到明文的回應。 */
export interface IssuedApiKey {
  api_key: ApiKey
  plaintext: string
  warning: string
}

export interface Overview {
  member: { id: number; name: string; email: string; company: string | null }
  active_subscription: Subscription | null
  usage: UsageRow[]
  recent_invoices: Invoice[]
  api_key_count: number
  mock_payment_enabled: boolean
}

export interface Paginated<T> {
  data: T[]
  total: number
  current_page: number
  last_page: number
}

/** 極簡 async 資料 hook(front-member 未用 TanStack Query)。 */
export function useApi<T>(fetcher: () => Promise<T>, deps: unknown[] = []): {
  data: T | null
  loading: boolean
  error: unknown
  reload: () => void
} {
  const [data, setData] = useState<T | null>(null)
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState<unknown>(null)
  const [nonce, setNonce] = useState(0)

  const reload = useCallback(() => setNonce((n) => n + 1), [])

  useEffect(() => {
    let alive = true
    const run = async () => {
      setLoading(true)
      setError(null)
      try {
        const d = await fetcher()
        if (alive) setData(d)
      } catch (e) {
        if (alive) setError(e)
      } finally {
        if (alive) setLoading(false)
      }
    }
    void run()
    return () => {
      alive = false
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [...deps, nonce])

  return { data, loading, error, reload }
}

export const fetchOverview = () => api.get<Overview>('/overview').then((r) => r.data)
export const fetchSubscriptions = () => api.get<Subscription[]>('/subscriptions').then((r) => r.data)
export const fetchInvoices = (page = 1) =>
  api.get<Paginated<Invoice>>('/invoices', { params: { page } }).then((r) => r.data)
export const fetchApiKeys = () => api.get<ApiKey[]>('/api-keys').then((r) => r.data)
export const createApiKey = (subscriptionId: number, name: string) =>
  api.post<IssuedApiKey>('/api-keys', { subscription_id: subscriptionId, name }).then((r) => r.data)
export const revokeApiKey = (id: number) => api.delete(`/api-keys/${id}`)

// 公開定價、訂閱方案、升降級、期末取消/恢復、換卡、統編載具與假金流收銀台
export const fetchPublicPlans = () => api.get<MemberPlansResponse>('/public-plans').then((r) => r.data)
export const fetchPlans = () => api.get<MemberPlansResponse>('/plans').then((r) => r.data)
export const fetchPlanChangePreview = (planId: number) =>
  api.get<PlanChangePreview>(`/plans/${planId}/change-preview`).then((r) => r.data)
export const createSubscribeCheckout = (planId: number) =>
  api.post<CheckoutCreated>('/checkout/subscribe', { plan_id: planId }).then((r) => r.data)
export const createInvoiceCheckout = (invoiceId: number) =>
  api.post<CheckoutCreated>(`/invoices/${invoiceId}/checkout`, {}).then((r) => r.data)
export const cancelSubscription = (subscriptionId: number, immediate = false) =>
  api.post<Subscription>(`/subscriptions/${subscriptionId}/cancel`, { immediate }).then((r) => r.data)
export const reactivateSubscription = (subscriptionId: number) =>
  api.post<Subscription>(`/subscriptions/${subscriptionId}/reactivate`, {}).then((r) => r.data)
export const scheduleDowngrade = (subscriptionId: number, planId: number) =>
  api.post<Subscription>(`/subscriptions/${subscriptionId}/schedule-downgrade`, { plan_id: planId }).then((r) => r.data)
export const cancelScheduledDowngrade = (subscriptionId: number) =>
  api.delete<Subscription>(`/subscriptions/${subscriptionId}/schedule-downgrade`).then((r) => r.data)
export const startCardUpdate = (subscriptionId: number) =>
  api.post<CheckoutCreated>(`/subscriptions/${subscriptionId}/payment-method`, {}).then((r) => r.data)
export const fetchBillingProfile = () => api.get<BillingProfile>('/billing-profile').then((r) => r.data)
export const updateBillingProfile = (payload: BillingProfile) =>
  api.put<BillingProfile>('/billing-profile', payload).then((r) => r.data)
export const fetchMockTransaction = (merchantTradeNo: string) =>
  api.get<MockCheckoutDetail>(`/mock-gateway/transactions/${encodeURIComponent(merchantTradeNo)}`).then((r) => r.data)
export const submitMockTransaction = (
  merchantTradeNo: string,
  payload: {
    scenario: MockScenarioOption['key']
    simulate_duplicate_webhook?: boolean
    checkout_fields?: Record<string, string>
    card_brand?: string
    card_last4?: string
    card_exp?: string
  },
) =>
  api
    .post<MockSubmitResult>(`/mock-gateway/transactions/${encodeURIComponent(merchantTradeNo)}/submit`, payload)
    .then((r) => r.data)

/** 可以發行金鑰的訂閱狀態(與後端 Subscription::LIVE_STATUSES 一致)。 */
export const LIVE_STATUSES = ['active', 'trialing', 'past_due']

export function isExpired(key: ApiKey): boolean {
  return key.expires_at !== null && new Date(key.expires_at).getTime() <= Date.now()
}

// ---- 顯示輔助 ----

export function fmtDate(iso: string | null): string {
  if (!iso) return '—'
  return iso.slice(0, 10)
}

export function fmtMoney(amount: string | number, currency: string): string {
  const n = typeof amount === 'string' ? Number(amount) : amount
  return `${currency} ${n.toLocaleString('en-US', { minimumFractionDigits: 0, maximumFractionDigits: 2 })}`
}

export function fmtNumber(n: number): string {
  return n.toLocaleString('en-US')
}
