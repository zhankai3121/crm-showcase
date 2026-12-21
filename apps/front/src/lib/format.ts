export const fmtMoney = (amount: string | number, currency = 'TWD'): string =>
  new Intl.NumberFormat('zh-TW', { style: 'currency', currency, maximumFractionDigits: 2 }).format(Number(amount))

export const fmtNum = (n: number): string => new Intl.NumberFormat('zh-TW').format(n)

export const fmtDate = (s?: string | null): string =>
  s ? new Date(s).toLocaleDateString('zh-TW') : '—'

export const fmtDateTime = (s?: string | null): string =>
  s ? new Date(s).toLocaleString('zh-TW', { hour12: false }) : '—'

/** 相對時間(粗略,給活動流用)。 */
export function fmtRelative(s?: string | null): string {
  if (!s) return '—'
  const diff = Date.now() - new Date(s).getTime()
  const m = Math.round(diff / 60000)
  if (m < 1) return '剛剛'
  if (m < 60) return `${m} 分鐘前`
  const h = Math.round(m / 60)
  if (h < 24) return `${h} 小時前`
  const d = Math.round(h / 24)
  if (d < 30) return `${d} 天前`
  return fmtDate(s)
}
