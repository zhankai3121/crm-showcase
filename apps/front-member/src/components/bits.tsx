import { Chip, Spinner } from '@heroui/react'
import type { ReactNode } from 'react'

type ChipColor = 'default' | 'primary' | 'secondary' | 'success' | 'warning' | 'danger'

// 訂閱 / 帳單 / 金鑰狀態 → 顏色 + 中文標籤。
const STATUS: Record<string, { color: ChipColor; label: string }> = {
  // subscription
  active: { color: 'success', label: '生效中' },
  trialing: { color: 'secondary', label: '試用中' },
  past_due: { color: 'warning', label: '待付款' },
  suspended: { color: 'danger', label: '已暫停' },
  canceled: { color: 'default', label: '已取消' },
  // invoice
  draft: { color: 'default', label: '草稿' },
  issued: { color: 'primary', label: '已開立' },
  paid: { color: 'success', label: '已付款' },
  void: { color: 'default', label: '已作廢' },
  // payment transaction
  pending: { color: 'warning', label: '待付款' },
  failed: { color: 'danger', label: '付款失敗' },
  // api key
  revoked: { color: 'danger', label: '已撤銷' },
}

export function StatusChip({ status }: { status: string }) {
  const s = STATUS[status] ?? { color: 'default' as ChipColor, label: status }
  return (
    <Chip size="sm" variant="flat" color={s.color}>
      {s.label}
    </Chip>
  )
}

// 卡片外殼(白面板 + 柔陰影,登場動畫掛 .card)。
export function Card({
  id,
  title,
  action,
  children,
  className = '',
}: {
  id?: string
  title?: ReactNode
  action?: ReactNode
  children: ReactNode
  className?: string
}) {
  return (
    <section id={id} className={`card rounded-lg border border-border bg-surface p-6 shadow-card ${className}`}>
      {(title || action) && (
        <div className="mb-4 flex items-center justify-between">
          {title && <h2 className="font-display text-base font-semibold text-content">{title}</h2>}
          {action}
        </div>
      )}
      {children}
    </section>
  )
}

export function Loading() {
  return (
    <div className="grid place-items-center py-16">
      <Spinner color="primary" label="載入中…" />
    </div>
  )
}

export function ErrorState({ message }: { message: string }) {
  return <div className="rounded-lg border border-danger/30 bg-danger/5 p-6 text-center text-sm text-danger">{message}</div>
}

export function Empty({ children }: { children: ReactNode }) {
  return <div className="py-10 text-center text-sm text-content-faint">{children}</div>
}
