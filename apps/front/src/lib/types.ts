// dbap /admin API 回傳型別(對齊 docs/CONTRACTS.md §1)。金額為 DECIMAL → 以 string 回傳。

export interface Paginated<T> {
  data: T[]
  current_page: number
  last_page: number
  per_page: number
  total: number
}

export type MemberStatus = 'lead' | 'active' | 'suspended' | 'churned'

export interface Member {
  id: number
  name: string
  email: string
  company: string | null
  status: MemberStatus
  tax_id: string | null
  invoice_type: 'b2c' | 'b2b'
  tags: string[] | null
  notes: string | null
  subscriptions_count?: number
  created_at: string
}

export interface Plan {
  id: number
  code: string
  name: string
  description?: string | null
  price_monthly: string
  currency: string
  status: 'active' | 'archived'
  is_public?: boolean
  subscriptions_count?: number
  plan_feature_quotas?: PlanFeatureQuota[]
}

export interface Feature {
  id: number
  code: string
  name: string
  unit: 'characters' | 'minutes' | 'requests' | 'one_time'
  mode: 'sync' | 'async'
  status: 'active' | 'disabled' | 'beta'
  manifest: Record<string, unknown> | null
  plan_feature_quotas_count?: number
}

export interface PlanFeatureQuota {
  id: number
  plan_id: number
  feature_id: number
  included_quota: number | null
  overage_unit_price: string | null
  overage_block_size: number
  overage_cap: number | null
  rate_limit_per_min: number | null
  feature?: Feature
}

export type SubscriptionStatus = 'trialing' | 'active' | 'past_due' | 'canceled' | 'suspended'

export interface Subscription {
  id: number
  member_id: number
  plan_id: number
  status: SubscriptionStatus
  current_period_start: string
  current_period_end: string
  gateway: 'ecpay' | 'newebpay' | 'manual' | 'mock'
  gateway_subscription_ref?: string | null
  card_brand?: string | null
  card_last4?: string | null
  card_exp?: string | null
  canceled_at: string | null
  cancel_at_period_end?: boolean
  scheduled_plan_id?: number | null
  member?: Member
  plan?: Plan
  scheduled_plan?: Plan | null
}

export interface ApiKey {
  id: number
  member_id: number
  subscription_id: number
  name: string
  key_prefix: string
  status: 'active' | 'revoked'
  last_used_at: string | null
  /** 到期時間(null = 不過期)。輪換後的舊金鑰在寬限結束時到期。 */
  expires_at: string | null
  created_at: string
  member?: Pick<Member, 'id' | 'name' | 'email'>
}

export type InvoiceStatus = 'draft' | 'issued' | 'paid' | 'void'

export interface Invoice {
  id: number
  subscription_id: number
  period_start: string
  period_end: string
  flat_amount: string
  overage_amount: string
  total_amount: string
  refunded_amount?: string
  currency: string
  status: InvoiceStatus
  einvoice_number: string | null
  einvoice_status?: 'none' | 'issued' | 'voided' | 'credited'
  einvoice_allowance_number?: string | null
  issued_at: string | null
  refunded_at?: string | null
  refund_reason?: string | null
  subscription?: Subscription
}

export interface MemberActivity {
  id: number
  type: 'status_change' | 'note' | 'email' | 'subscription' | 'billing'
  summary: string
  meta: Record<string, unknown> | null
  created_at: string
  actor?: { id: number; name: string } | null
}

export interface UsageVsQuota {
  feature: string
  unit: string
  used: number
  included_quota: number | null
  overage_allowed: boolean
}

export interface MemberDetail {
  member: Member
  subscriptions: Subscription[]
  api_keys: ApiKey[]
  activities: MemberActivity[]
  usage: UsageVsQuota[]
  invoices: Invoice[]
}

export interface AuditChanges {
  old: Record<string, unknown>
  new: Record<string, unknown>
}

export interface AuditLog {
  id: number
  action: string
  target_type: string | null
  target_id: number | null
  meta: Record<string, unknown> | null
  changes: AuditChanges | null
  ip_address: string | null
  user_agent: string | null
  created_at: string
  actor?: { id: number; name: string; email: string } | null
}

export interface NotificationLog {
  id: number
  member_id: number | null
  email: string
  channel: string
  event: string
  subject: string
  status: 'sent' | 'failed'
  error: string | null
  meta: Record<string, unknown> | null
  sent_at: string | null
  created_at: string
  member?: { id: number; name: string; email: string } | null
}

export interface AnomalyEvent {
  id: number
  api_key_id: number | null
  type: 'spike' | 'multi_ip' | 'high_error' | 'geo'
  severity: 'info' | 'warning' | 'critical'
  detail: Record<string, unknown>
  resolved_at: string | null
  created_at: string
  api_key?: { id: number; member_id: number; key_prefix: string; status: string } | null
}

export interface AdminAgent {
  id: number
  name: string
  email: string
  status: 'active' | 'disabled'
  is_owner: boolean
  must_change_credentials: boolean
  permissions: string[]
  created_at: string
}

export interface PermissionCatalog {
  modules: Record<string, { label: string; abilities: string[] }>
  ability_labels: Record<string, string>
  templates: { key: string; label: string; permissions: string[] }[]
}

export type ServiceKey = 'dbap' | 'api' | 'front-admin' | 'front-member'

export interface SystemSettings {
  admin_2fa_enabled: boolean
  discord_webhook_url: string
  report_min_level: string
  report_enabled: Record<ServiceKey, boolean>
  sources: { key: ServiceKey; label: string }[]
  levels: string[]
  server_time: string
  timezone: string
}

export interface DashboardData {
  active_subscriptions: number
  /** 本月營收依幣別分組(不同幣別不能相加);金額是字串,避免前端再掉一次精度。 */
  mtd_revenue: { currency: string; amount: string }[]
  mtd_usage: { feature: string; unit: string; units: number }[]
  pending: {
    past_due_subscriptions: number
    draft_invoices: number
  }
  recent_anomalies: { id: number; type: string; severity: string; created_at: string }[]
}

export interface MockPaymentStatus {
  enabled: boolean
  einvoice_auto_issue: boolean
}

export interface PaymentTransactionRecord {
  id: number
  merchant_trade_no: string
  gateway: string
  type: 'subscribe' | 'invoice_pay' | 'recurring'
  status: 'pending' | 'paid' | 'failed' | 'canceled'
  subscription_id: number | null
  invoice_id: number | null
  amount: string
  currency: string
  gateway_trade_no: string | null
  failure_reason: string | null
  paid_at: string | null
  created_at: string
}

export interface PaymentWebhookEventRecord {
  id: number
  gateway: string
  event_id: string
  event_type: string
  merchant_trade_no: string | null
  signature_valid: boolean
  status: string
  created_at: string
}

export interface MockPaymentEventsResponse {
  transactions: PaymentTransactionRecord[]
  webhooks: PaymentWebhookEventRecord[]
}

export interface MockSimulateResult {
  scenario: string
  message: string
  rejected?: boolean
  replayed_event_id?: string
  subscription?: Subscription
  invoice?: Invoice | null
  webhook_result?: {
    status: string
    event_id: string
    event_type: string
    einvoice_number: string | null
    message: string
  } | null
}
