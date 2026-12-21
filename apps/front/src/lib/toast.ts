import { addToast } from '@heroui/react'
import { apiErrorInfo } from '@/lib/api'

/*
 * 操作回饋。兩條規則:
 *   1. 成功訊息要說「做了什麼」,不是「儲存成功」——操作者要能一眼確認影響範圍對不對。
 *   2. 失敗訊息給人看得懂的話,技術細節留在 log(見 03-前端 C2.4 錯誤訊息衛生)。
 * HeroUI 的 Toast 內建 aria-live,螢幕閱讀器讀得到。
 */

export function toastOk(message: string, detail?: string): void {
  addToast({ title: message, description: detail, color: 'success', timeout: 4000 })
}

export function toastFail(message: string, detail?: string): void {
  addToast({ title: message, description: detail, color: 'danger', timeout: 6000 })
}

/*
 * API 失敗的統一提示:訊息給人看,代碼與追蹤碼給客服查(04-後端 C4.3)。
 * request_id 對應後端日誌,使用者截圖回報時憑它就撈得到那一次請求的完整脈絡。
 */
export function toastApiError(title: string, error: unknown, fallback = '發生錯誤'): void {
  const info = apiErrorInfo(error, fallback)
  const trace = [info.code !== 'UNKNOWN' ? info.code : null, info.requestId || null].filter(Boolean).join(' · ')
  addToast({
    title,
    description: trace ? `${info.message}(${trace})` : info.message,
    color: 'danger',
    timeout: 8000,
  })
}
