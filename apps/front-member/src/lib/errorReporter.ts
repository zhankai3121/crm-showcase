import { api } from '@/lib/api'

// 把會員前端(front-member)的瀏覽器錯誤 POST 回 dbap → 落地 frontend.log + 依 front-member 開關轉 Discord。
// 端點需登入;憑證在 HttpOnly cookie 裡 JS 看不到,所以不預先判斷有沒有登入——
// 直接送,未登入時後端回 401,catch 掉即可。輕量去重,避免同一錯誤洗版。

const seen = new Set<string>()

function send(level: 'error' | 'warning', message: string, stack?: string): void {
  if (!message) return

  const sig = `${level}:${message}`.slice(0, 200)
  if (seen.has(sig)) return
  seen.add(sig)
  if (seen.size > 100) seen.clear()

  // 失敗就算了:報錯管道自己壞掉不該再炸。
  api.post('/client-errors', { level, message, url: location.href, stack }).catch(() => {})
}

let installed = false

/** 在 app 啟動時呼叫一次,掛上全域錯誤監聽。 */
export function installErrorReporter(): void {
  if (installed) return
  installed = true

  window.addEventListener('error', (e) => {
    send('error', e.message || String(e.error), e.error?.stack)
  })

  window.addEventListener('unhandledrejection', (e) => {
    const r = e.reason
    send('error', r?.message ?? String(r), r?.stack)
  })
}
