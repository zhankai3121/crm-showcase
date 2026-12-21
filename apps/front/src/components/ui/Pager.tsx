import { Button } from '@heroui/react'

/**
 * 列表分頁。
 *
 * 後端每頁 20 筆,沒有這個元件的話第 21 筆之後的資料在畫面上**根本到不了**——
 * 稽核紀錄到不了,稽核就形同虛設。
 *
 * 刻意只做上一頁 / 下一頁 + 目前位置:後台靠篩選找資料,列滿頁碼只會把列表下方塞滿,
 * 幾十頁時也幫不上忙。HeroUI 的 Button 是真的 <button>,所以鍵盤與螢幕閱讀器都能操作。
 */
export function Pager({
  page,
  lastPage,
  total,
  onPage,
}: {
  page: number
  lastPage: number
  total: number
  onPage: (page: number) => void
}) {
  if (lastPage <= 1) return null

  return (
    <nav aria-label="分頁" className="mt-4 flex flex-wrap items-center justify-between gap-3">
      <span className="font-mono text-xs text-content-faint">
        第 {page} / {lastPage} 頁 · 共 {total} 筆
      </span>
      <div className="flex gap-2">
        <Button size="sm" variant="flat" isDisabled={page <= 1} onPress={() => onPage(page - 1)} aria-label="上一頁">
          上一頁
        </Button>
        <Button size="sm" variant="flat" isDisabled={page >= lastPage} onPress={() => onPage(page + 1)} aria-label="下一頁">
          下一頁
        </Button>
      </div>
    </nav>
  )
}
