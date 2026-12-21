import { Chip } from '@heroui/react'

type ChipColor = 'default' | 'primary' | 'secondary' | 'success' | 'warning' | 'danger'

const MAP: Record<string, ChipColor> = {
  active: 'success',
  lead: 'primary',
  trialing: 'primary',
  suspended: 'warning',
  past_due: 'warning',
  churned: 'default',
  canceled: 'default',
  revoked: 'danger',
  disabled: 'default',
  beta: 'secondary',
  draft: 'default',
  issued: 'primary',
  paid: 'success',
  void: 'danger',
  ready: 'success',
  training: 'warning',
  pending: 'warning',
  failed: 'danger',
  // 通知發信 + 異常嚴重度
  sent: 'success',
  critical: 'danger',
  warning: 'warning',
  info: 'primary',
}

export function StatusChip({ status }: { status: string }) {
  return (
    <Chip size="sm" variant="flat" color={MAP[status] ?? 'default'} className="font-mono">
      {status}
    </Chip>
  )
}
