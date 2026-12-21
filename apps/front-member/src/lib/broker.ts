/*
 * 使用 Google 登入(經 OAuth broker)。起跑點是 dbap 的轉址端點,必須整頁導覽(<a href>),
 * 不能用 XHR:要真的離開本站到 broker / Google,state 與 PKCE 存在 session cookie 裡。
 * 已登入時走同一個網址 = 綁定到自己。
 */
export const BROKER_SIGN_IN_URL = '/member/auth/broker/redirect'

// callback 以 ?broker_error=<代碼> 帶回(URL 裡只放代碼,文案在這)。代碼見 dbap App\Support\Broker\LinkRefused。
const MESSAGES: Record<string, string> = {
  SIGN_IN_FAILED: 'Google 登入失敗,請再試一次。',
  MANUAL_LINK_REQUIRED: '此 email 已有會員帳號。請先用密碼登入,再到總覽頁綁定 Google 帳號。',
  NO_ACCOUNT: '找不到這個 Google 帳號對應的會員。請先用密碼登入後綁定,或聯絡客服開通帳號。',
  INACTIVE: '帳號目前未啟用,請聯絡客服。',
  LINKED_TO_ANOTHER_MEMBER: '這個 Google 帳號已綁定其他會員。',
  MEMBER_HAS_ANOTHER_LINK: '你的帳號已綁定另一個 Google 帳號,請先解除綁定。',
  INCOMPLETE_IDENTITY: 'Google 未提供 email,無法登入。',
  // 刻意不透露該 email 是否已註冊。
  UNVERIFIED_EMAIL: '你的 Google 帳號 email 尚未驗證,無法用它登入。',
}

export function brokerErrorMessage(code: string): string {
  return MESSAGES[code] ?? MESSAGES.SIGN_IN_FAILED
}
