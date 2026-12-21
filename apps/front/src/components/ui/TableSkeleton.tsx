/**
 * 列表載入骨架。取代「載入中…」文字:高度與真實表格相近,資料進來時版面不跳(CLS)。
 */
export function TableSkeleton({ rows = 6 }: { rows?: number }) {
  return (
    <div className="animate-pulse overflow-hidden rounded-lg border border-border bg-surface" aria-busy="true" aria-label="載入中">
      <div className="h-10 border-b border-border bg-surface-2" />
      {Array.from({ length: rows }).map((_, i) => (
        <div key={i} className="flex items-center gap-4 border-b border-border-soft px-4 py-3 last:border-0">
          <div className="h-3 w-1/4 rounded bg-surface-2" />
          <div className="h-3 w-1/6 rounded bg-surface-2" />
          <div className="h-3 w-1/5 rounded bg-surface-2" />
          <div className="ml-auto h-3 w-16 rounded bg-surface-2" />
        </div>
      ))}
    </div>
  )
}
