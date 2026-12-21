import { useRef } from 'react'
import { useQuery } from '@tanstack/react-query'
import { useGSAP } from '@gsap/react'
import gsap from 'gsap'
import { api } from '@/lib/api'
import type { DashboardData } from '@/lib/types'
import { fmtMoney, fmtNum } from '@/lib/format'
import { PageHeader } from '@/components/ui/PageHeader'
import { QueryState } from '@/components/ui/QueryState'

function StatCard({ label, value, hint }: { label: string; value: string; hint?: string }) {
  return (
    <div className="card rounded-lg border border-border bg-surface p-5">
      <div className="text-xs font-medium uppercase tracking-wide text-content-muted">{label}</div>
      <div className="mt-2 font-display text-3xl font-semibold text-content">{value}</div>
      {hint && <div className="mt-1 font-mono text-xs text-content-faint">{hint}</div>}
    </div>
  )
}

/** 本月營收:每個幣別各一行(不同幣別不能相加)。 */
function RevenueCard({ rows }: { rows: DashboardData['mtd_revenue'] }) {
  return (
    <div className="card rounded-lg border border-border bg-surface p-5">
      <div className="text-xs font-medium uppercase tracking-wide text-content-muted">本月營收</div>
      {rows.length === 0 ? (
        <div className="mt-2 font-display text-3xl font-semibold text-content">{fmtMoney(0)}</div>
      ) : (
        <div className="mt-2 space-y-1">
          {rows.map((r) => (
            <div key={r.currency} className="font-display text-3xl font-semibold text-content">
              {fmtMoney(r.amount, r.currency)}
            </div>
          ))}
        </div>
      )}
      <div className="mt-1 font-mono text-xs text-content-faint">已開立 + 已付</div>
    </div>
  )
}

export default function Dashboard() {
  const root = useRef<HTMLDivElement>(null)
  const { data, isLoading, error } = useQuery({
    queryKey: ['dashboard'],
    queryFn: async () => (await api.get<DashboardData>('/dashboard')).data,
  })

  useGSAP(
    () => {
      if (data) gsap.from('.card', { y: 16, autoAlpha: 0, duration: 0.4, ease: 'power3.out', stagger: 0.06 })
    },
    { scope: root, dependencies: [data] },
  )

  return (
    <div ref={root}>
      <PageHeader title="儀表板" subtitle="平台總覽" />
      <QueryState isLoading={isLoading} error={error}>
        {data && (
          <>
            <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
              <StatCard label="活躍訂閱" value={fmtNum(data.active_subscriptions)} />
              <RevenueCard rows={data.mtd_revenue} />
              <StatCard
                label="待處理"
                value={fmtNum(data.pending.past_due_subscriptions + data.pending.draft_invoices)}
                hint={`逾期 ${data.pending.past_due_subscriptions} · 草稿帳單 ${data.pending.draft_invoices}`}
              />
              <StatCard label="近期異常" value={fmtNum(data.recent_anomalies.length)} hint="未處理" />
            </div>

            <div className="card mt-6 rounded-lg border border-border bg-surface p-5">
              <h2 className="mb-4 font-display text-lg font-semibold text-content">本月用量</h2>
              {data.mtd_usage.length === 0 ? (
                <p className="text-sm text-content-faint">本月尚無用量</p>
              ) : (
                <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                  {data.mtd_usage.map((u) => (
                    <div key={u.feature} className="rounded-md border border-border-soft bg-bg-elevated p-4">
                      <div className="font-mono text-sm text-accent">{u.feature}</div>
                      <div className="mt-1 font-display text-2xl text-content">{fmtNum(u.units)}</div>
                      <div className="font-mono text-xs text-content-faint">{u.unit}</div>
                    </div>
                  ))}
                </div>
              )}
            </div>
          </>
        )}
      </QueryState>
    </div>
  )
}
