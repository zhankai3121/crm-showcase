import { useEffect, useRef, useState } from 'react'
import { Link, useSearchParams } from 'react-router-dom'
import { Button } from '@heroui/react'
import { useGSAP } from '@gsap/react'
import gsap from 'gsap'
import { useAuth } from '@/auth'
import { Card, Empty, ErrorState, Loading, StatusChip } from '@/components/bits'
import { useBranding } from '@/lib/branding'
import { BROKER_SIGN_IN_URL, brokerErrorMessage } from '@/lib/broker'
import { toastApiError, toastFail, toastOk } from '@/lib/toast'
import {
  fetchOverview,
  fmtDate,
  fmtMoney,
  fmtNumber,
  useApi,
  type UsageRow,
} from '@/lib/self'
import { apiError } from '@/lib/api'

export default function Dashboard() {
  const { data, loading, error } = useApi(fetchOverview)
  const root = useRef<HTMLDivElement>(null)

  useGSAP(
    () => {
      if (data) gsap.from('.card', { y: 16, autoAlpha: 0, duration: 0.4, ease: 'power3.out', stagger: 0.06 })
    },
    { scope: root, dependencies: [data] },
  )

  if (loading) return <Loading />
  if (error) return <ErrorState message={apiError(error, '載入總覽失敗')} />
  if (!data) return null

  const sub = data.active_subscription

  return (
    <div ref={root} className="space-y-6">
      <div>
        <h1 className="font-display text-2xl font-bold text-content">歡迎,{data.member.name}</h1>
        <p className="mt-1 text-sm text-content-muted">{data.member.email}</p>
      </div>

      <div className="grid gap-6 md:grid-cols-3">
        <Card
          id="member-dashboard-subscription-card"
          title="目前訂閱"
          action={
            data.mock_payment_enabled ? (
              <Link id="member-dashboard-plans-link" to="/plans" className="text-sm font-medium text-accent hover:underline">
                {sub ? '切換方案 →' : '選擇方案 →'}
              </Link>
            ) : undefined
          }
          className="md:col-span-2"
        >
          {sub ? (
            <div className="space-y-4">
              <div className="flex flex-wrap items-center justify-between gap-4">
                <div>
                  <div className="flex items-center gap-3">
                    <span className="font-display text-xl font-bold text-content">{sub.plan?.name ?? '—'}</span>
                    <StatusChip status={sub.status} />
                  </div>
                  <p className="mt-1 font-mono text-xs text-content-faint">{sub.plan?.code}</p>
                  <p className="mt-3 text-sm text-content-muted">
                    本期:{fmtDate(sub.current_period_start)} ～ {fmtDate(sub.current_period_end)}
                  </p>
                  {sub.card_last4 && (
                    <p id="member-dashboard-card-last4" className="mt-1 font-mono text-xs text-content-faint">
                      付款方式:{sub.card_brand ?? 'Card'} •••• {sub.card_last4}
                    </p>
                  )}
                  {sub.cancel_at_period_end && (
                    <p id="member-dashboard-cancel-end-note" className="mt-1 text-xs text-warning">
                      已預約於期末({fmtDate(sub.current_period_end)})終止續訂
                    </p>
                  )}
                  {sub.scheduled_plan && (
                    <p id="member-dashboard-scheduled-plan-note" className="mt-1 text-xs text-accent">
                      下期將自動切換為:{sub.scheduled_plan.name}
                    </p>
                  )}
                </div>
                {sub.plan && (
                  <div className="text-right">
                    <div className="font-display text-2xl font-bold text-content">
                      {fmtMoney(sub.plan.price_monthly, sub.plan.currency)}
                    </div>
                    <div className="text-xs text-content-faint">每月</div>
                  </div>
                )}
              </div>
              {sub.status === 'past_due' && (
                <div
                  id="member-dashboard-past-due-banner"
                  className="flex flex-wrap items-center justify-between gap-2 rounded-md border border-warning/40 bg-warning/10 px-4 py-2.5 text-xs text-warning"
                >
                  <span>您有尚未付款的帳單,請於寬限期內完成補繳以免服務暫停。</span>
                  <Link id="member-dashboard-pay-now-link" to="/invoices" className="font-semibold underline">
                    前往帳單付款 →
                  </Link>
                </div>
              )}
            </div>
          ) : (
            <div id="member-dashboard-no-sub" className="flex flex-wrap items-center justify-between gap-4 py-4">
              <span className="text-sm text-content-faint">目前沒有生效中的訂閱。</span>
              {data.mock_payment_enabled && (
                <Button id="member-dashboard-subscribe-cta" as={Link} to="/plans" size="sm" color="primary">
                  立即選擇方案
                </Button>
              )}
            </div>
          )}
        </Card>

        <Card title="API 金鑰">
          <div className="flex h-full flex-col items-start justify-between">
            <div className="font-display text-4xl font-bold text-content">{data.api_key_count}</div>
            <Link to="/api-keys" className="mt-4 text-sm font-medium text-accent hover:underline">
              查看金鑰 →
            </Link>
          </div>
        </Card>
      </div>

      <Card
        title="本期用量"
        action={<EstimatedOverage rows={data.usage} />}
      >
        {data.usage.length === 0 ? (
          <Empty>此方案尚未設定計量功能。</Empty>
        ) : (
          <div className="space-y-5">
            {data.usage.map((u) => (
              <UsageBar key={u.feature} row={u} />
            ))}
          </div>
        )}
      </Card>

      <Card
        title="近期帳單"
        action={
          <Link to="/invoices" className="text-sm font-medium text-accent hover:underline">
            全部 →
          </Link>
        }
      >
        {data.recent_invoices.length === 0 ? (
          <Empty>尚無帳單。</Empty>
        ) : (
          <ul className="divide-y divide-border-soft">
            {data.recent_invoices.map((inv) => (
              <li key={inv.id} className="flex items-center justify-between py-3">
                <div>
                  <div className="font-mono text-sm text-content">#{inv.id}</div>
                  <div className="text-xs text-content-faint">
                    {fmtDate(inv.period_start)} ～ {fmtDate(inv.period_end)}
                  </div>
                </div>
                <div className="flex items-center gap-4">
                  <span className="font-display font-semibold text-content">
                    {fmtMoney(inv.total_amount, inv.currency)}
                  </span>
                  <StatusChip status={inv.status} />
                </div>
              </li>
            ))}
          </ul>
        )}
      </Card>

      <GoogleLinkCard />
    </div>
  )
}

/*
 * Google 綁定 / 解除綁定。綁定是整頁導覽到 broker(見 lib/broker.ts),結果由 callback 以
 * ?broker=linked 或 ?broker_error=<代碼> 帶回總覽頁。既有會員只能在這裡先綁定,
 * 之後登入頁的「使用 Google 登入」才認得他(後端不以 email 自動綁定)。
 */
function GoogleLinkCard() {
  const { member, unlinkGoogle } = useAuth()
  const { googleLogin } = useBranding()
  const [searchParams, setSearchParams] = useSearchParams()
  const [busy, setBusy] = useState(false)
  const handled = useRef(false) // StrictMode 會跑兩次 effect,提示只出一次

  useEffect(() => {
    const linked = searchParams.get('broker') === 'linked'
    const code = searchParams.get('broker_error')
    if (handled.current || (!linked && !code)) return
    handled.current = true
    if (linked) toastOk('已綁定 Google 帳號', '之後可在登入頁用「使用 Google 登入」。')
    else toastFail('Google 綁定失敗', brokerErrorMessage(code ?? ''))
    setSearchParams({}, { replace: true })
  }, [searchParams, setSearchParams])

  if (!member || (!googleLogin && !member.google_linked)) return null

  const unlink = async () => {
    setBusy(true)
    try {
      await unlinkGoogle()
      toastOk('已解除 Google 綁定', '之後只能用密碼登入,可隨時重新綁定。')
    } catch (err) {
      toastApiError('解除綁定失敗', err)
    } finally {
      setBusy(false)
    }
  }

  return (
    <Card title="Google 登入">
      <div className="flex flex-wrap items-center justify-between gap-4">
        <p className="text-sm text-content-muted">
          {member.google_linked
            ? '已綁定 Google 帳號,可在登入頁用「使用 Google 登入」。'
            : '綁定後,登入頁可直接用 Google 帳號登入。'}
        </p>
        {member.google_linked ? (
          <Button size="sm" variant="bordered" color="danger" isLoading={busy} onPress={() => void unlink()}>
            解除綁定
          </Button>
        ) : (
          <a
            href={BROKER_SIGN_IN_URL}
            className="rounded-small border-2 border-default-200 px-3 py-1.5 text-sm font-medium text-content transition-colors hover:bg-default-100"
          >
            綁定 Google 帳號
          </a>
        )}
      </div>
    </Card>
  )
}

/*
 * 本期預估超量費。和關帳用同一條公式(後端 OverageCalculator),但用量是「目前已回報」的數字,
 * 所以一定要標「預估」:最後一兩分鐘的呼叫還在路上,帳單才是準的。
 * 同一個方案只有一種幣別;金額以分為單位加總,避免浮點相加的誤差。
 */
function EstimatedOverage({ rows }: { rows: UsageRow[] }) {
  const billable = rows.filter((r) => r.overage_units > 0)
  if (billable.length === 0) return null

  const cents = billable.reduce((sum, r) => sum + Math.round(Number(r.estimated_overage_amount) * 100), 0)
  return (
    <div className="text-right">
      <div className="font-display text-sm font-semibold text-warning">
        預估超量 {fmtMoney((cents / 100).toFixed(2), billable[0].currency)}
      </div>
      <div className="text-xs text-content-faint">依目前已回報用量,實際以帳單為準</div>
    </div>
  )
}

function UsageBar({ row }: { row: UsageRow }) {
  const included = row.included_quota
  const unlimited = included === null
  const hardCap = !row.overage_allowed && included !== null
  const capTotal = included !== null && row.overage_cap !== null ? included + row.overage_cap : null

  const pct = unlimited || included === 0 ? (row.used > 0 ? 100 : 0) : Math.min(100, (row.used / included) * 100)
  const over = included !== null && row.used > included
  const barColor = over ? 'bg-warning' : 'bg-accent'

  return (
    <div>
      <div className="mb-1.5 flex items-baseline justify-between text-sm">
        <span className="font-medium text-content">{row.feature}</span>
        <span className="font-mono text-xs text-content-muted">
          {fmtNumber(row.used)}
          {unlimited ? ' / 無限' : ` / ${fmtNumber(included)}`} {row.unit}
        </span>
      </div>
      <div className="h-2 overflow-hidden rounded-full bg-surface-2">
        <div className={`h-full rounded-full ${barColor}`} style={{ width: `${pct}%` }} />
      </div>
      <div className="mt-1 text-xs text-content-faint">
        {unlimited
          ? '無限內含'
          : over
            ? hardCap
              ? '已達內含額度(不可超量)'
              : capTotal !== null
                ? `超量中(上限 ${fmtNumber(capTotal)} ${row.unit})`
                : '超量中(依用量計費)'
            : hardCap
              ? '硬上限,不可超量'
              : row.overage_allowed
                ? '超出內含後依用量計費'
                : ''}
        {row.overage_units > 0 && (
          <span className="ml-2 font-mono text-warning">
            超量 {fmtNumber(row.overage_units)} {row.unit} ≈ {fmtMoney(row.estimated_overage_amount, row.currency)}
          </span>
        )}
      </div>
    </div>
  )
}
