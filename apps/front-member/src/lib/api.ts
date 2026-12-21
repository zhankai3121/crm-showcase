import axios from 'axios'

/*
 * 後端呼叫一律走「同網域相對路徑」:瀏覽器打自己的 host,
 * 由 vite dev server(開發)或 nginx(正式)在容器網路內轉給 dbap。
 *
 * 兩個理由:
 *   1. dbap 不必上外網(見 CLAUDE.md §9)。
 *   2. cookie 認證的前提。session cookie 是 HttpOnly 的——JS 讀不到,XSS 就偷不走;
 *      但跨網域的 cookie 在現代瀏覽器上等於沒有,所以前後端必須同源。
 */
const baseURL = '/member'

export const api = axios.create({
  baseURL,
  withCredentials: true, // 帶上 session cookie
  withXSRFToken: true, // 把 XSRF-TOKEN cookie 放進 X-XSRF-TOKEN 標頭(CSRF 防護)
  headers: { Accept: 'application/json' },
})

/*
 * 「這個瀏覽器剛才登入過」的提示 cookie(後端 SignedInHint 發的,非 HttpOnly)。
 * 真正的憑證是 JS 讀不到的 session cookie;這支只用來省掉冷啟動那次註定 401 的 /me。
 */
const SIGNED_IN_HINT = 'crm_signed_in_member'

export function wasSignedIn(): boolean {
  return document.cookie.split('; ').some((c) => c === `${SIGNED_IN_HINT}=1`)
}

/** dbap 提供的檔案(logo / icon)也走同網域相對路徑。 */
export const dbapAssetBase = ''

// CSRF cookie 只需要拿一次;之後 Laravel 會在每個回應更新它。
let csrfRequest: Promise<unknown> | null = null

export function ensureCsrfCookie(): Promise<unknown> {
  csrfRequest ??= api.get('/csrf-cookie')
  return csrfRequest
}

api.interceptors.request.use(async (config) => {
  const method = (config.method ?? 'get').toLowerCase()
  // 寫入前確保手上有 CSRF token(GET/HEAD 不需要,也避免遞迴)
  if (method !== 'get' && method !== 'head') await ensureCsrfCookie()
  return config
})

api.interceptors.response.use(
  (res) => res,
  (error) => {
    // 419 = CSRF token 過期(session 過期常見);與 401 一樣要回登入頁重來。
    const status = error.response?.status
    if ((status === 401 || status === 419) && location.pathname !== '/login') {
      csrfRequest = null
      location.assign('/login')
    }
    return Promise.reject(error)
  },
)

/*
 * 後端錯誤契約(04-後端 C4.3):
 *   { error: { code, message, request_id, details }, message, errors? }
 * code 穩定可判斷,request_id 讓使用者回報時客服撈得到完整日誌。
 */
export interface ApiErrorInfo {
  code: string
  message: string
  requestId: string
  details: Record<string, string[]>
}

interface ErrorBody {
  error?: { code?: string; message?: string; request_id?: string; details?: Record<string, string[]> }
  message?: string
  errors?: Record<string, string[]>
}

/** 取結構化錯誤資訊(拿不到就給 fallback)。 */
export function apiErrorInfo(error: unknown, fallback = '發生錯誤'): ApiErrorInfo {
  const data = axios.isAxiosError(error) ? (error.response?.data as ErrorBody | undefined) : undefined
  const details = data?.error?.details ?? data?.errors ?? {}
  // 欄位驗證錯誤:第一則欄位訊息比通用句子有用。
  const firstFieldMessage = Object.values(details).flat()[0]

  return {
    code: data?.error?.code ?? 'UNKNOWN',
    message: firstFieldMessage ?? data?.error?.message ?? data?.message ?? fallback,
    requestId: data?.error?.request_id ?? '',
    details: details as Record<string, string[]>,
  }
}

/** 取可直接顯示的錯誤字串。 */
export function apiError(error: unknown, fallback = '發生錯誤'): string {
  return apiErrorInfo(error, fallback).message
}
