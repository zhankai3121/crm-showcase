/**
 * 換頁時的骨架(lazy chunk 下載中)。用固定高度的佔位塊而不是轉圈圈:
 * 版面不跳動,使用者也看得出「接下來會出現什麼形狀」。
 */
export function PageFallback() {
  return (
    <div className="animate-pulse space-y-4 py-2" aria-busy="true" aria-label="載入中">
      <div className="h-8 w-48 rounded bg-surface-2" />
      <div className="h-4 w-72 rounded bg-surface-2" />
      <div className="h-64 rounded-lg border border-border bg-surface" />
    </div>
  )
}
