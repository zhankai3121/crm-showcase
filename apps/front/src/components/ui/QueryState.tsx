import type { ReactNode } from 'react'
import { apiErrorInfo } from '@/lib/api'
import { TableSkeleton } from '@/components/ui/TableSkeleton'

export function QueryState({
  isLoading,
  error,
  empty,
  emptyText = '沒有資料',
  children,
}: {
  isLoading: boolean
  error?: unknown
  empty?: boolean
  emptyText?: string
  children: ReactNode
}) {
  // 骨架而不是「載入中…」:資料進來時版面不跳動(CLS),也讓人先看到將出現的形狀。
  if (isLoading) {
    return <TableSkeleton />
  }
  if (error) {
    // 錯誤畫面就是使用者會截圖的那一張:把代碼與追蹤碼放上去,客服憑它撈得到後端日誌(C4.3)。
    const info = apiErrorInfo(error, '載入失敗')

    return (
      <div role="alert" className="py-16 text-center text-sm text-danger">
        {info.message}
        {info.requestId && (
          <div className="mt-2 font-mono text-xs text-content-faint">
            {info.code} · {info.requestId}
          </div>
        )}
      </div>
    )
  }
  if (empty) {
    return <div className="py-16 text-center text-sm text-content-faint">{emptyText}</div>
  }
  return <>{children}</>
}
