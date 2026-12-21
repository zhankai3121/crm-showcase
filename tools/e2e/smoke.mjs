/*
 * E2E 煙霧測試(08-測試 C1.4:PR 閘門的 E2E smoke)。
 *
 * 對「已經跑起來的堆疊」做真實瀏覽器操作:登入 → 走完主要頁面 → 檢查 console error。
 * 這一層抓的是單元 / 整合測試看不到的東西:前端路由、資料契約對不上、CSRF / cookie
 * 設定錯誤——後端測試全綠但畫面是白的,這個測試才會紅。
 *
 * 用法(需要一組真實帳密,不放進版控;owner 有 2FA 時加 ADMIN_TOTP_SECRET=<base32 secret>):
 *   ADMIN_URL=http://localhost:15173 ADMIN_USER=... ADMIN_PASSWORD=... ADMIN_TOTP_SECRET=... \
 *   MEMBER_URL=http://localhost:15174 MEMBER_USER=... MEMBER_PASSWORD=... \
 *   node tools/e2e/smoke.mjs
 *
 * host 沒有瀏覽器相依時用官方映像跑:
 *   docker run --rm --network host -v "$PWD":/w -w /w \
 *     -e PLAYWRIGHT_BROWSERS_PATH=/ms-playwright -e ADMIN_URL=... \
 *     mcr.microsoft.com/playwright:v1.56.0-noble node tools/e2e/smoke.mjs
 */
import { createHmac } from 'node:crypto'
import { chromium } from 'playwright'

/*
 * RFC 6238 TOTP(SHA1、30 秒、6 位數)。owner 被強制啟用 2FA(AUTH_REQUIRE_2FA_ROLES)之後,
 * 煙霧測試要能自己過驗證碼那一步 —— 否則每一頁都會被導到「設定」,而頁面照樣有標題,測試會假性通過。
 */
function totp(base32Secret, now = Date.now()) {
  const alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567'
  let bits = ''
  for (const ch of base32Secret.replace(/=+$/, '').toUpperCase()) {
    const v = alphabet.indexOf(ch)
    if (v < 0) throw new Error('ADMIN_TOTP_SECRET 不是合法的 base32')
    bits += v.toString(2).padStart(5, '0')
  }
  const key = Buffer.from(bits.match(/.{8}/g).map((b) => parseInt(b, 2)))
  const counter = Buffer.alloc(8)
  counter.writeBigUInt64BE(BigInt(Math.floor(now / 1000 / 30)))
  const hmac = createHmac('sha1', key).update(counter).digest()
  const offset = hmac[hmac.length - 1] & 0xf
  const bin = hmac.readUInt32BE(offset) & 0x7fffffff
  return String(bin % 1_000_000).padStart(6, '0')
}

const ADMIN_PAGES = [
  ['/', '儀表板'], ['/members', '客戶'], ['/plans', '方案'], ['/subscriptions', '訂閱'],
  ['/api-keys', 'API Keys'], ['/features', '功能'], ['/invoices', '帳單'], ['/audit', '稽核'],
  ['/notifications', '發信'], ['/anomalies', '異常'], ['/settings', '設定'], ['/system', '系統'],
  ['/sub-admins', '子管理員'],
]
const MEMBER_PAGES = [['/', '總覽'], ['/invoices', '帳單'], ['/api-keys', '金鑰']]

const errors = []

async function sweep(browser, { base, user, password, totpSecret, pages, userSelector }) {
  const ctx = await browser.newContext({ viewport: { width: 1440, height: 900 } })
  ctx.on('page', (p) => {
    p.on('console', (m) => m.type() === 'error' && errors.push(`${p.url()} :: ${m.text()}`))
    p.on('pageerror', (e) => errors.push(`${p.url()} :: ${e.message}`))
  })

  const page = await ctx.newPage()
  await page.goto(`${base}/login`, { waitUntil: 'networkidle' })
  await page.fill(userSelector, user)
  await page.fill('input[type="password"]', password)
  await page.click('button[type="submit"]')

  // 有 2FA 的帳號:登入頁會切成驗證碼那一段。
  const codeInput = page.locator('input[autocomplete="one-time-code"]')
  if (await codeInput.waitFor({ timeout: 3000 }).then(() => true).catch(() => false)) {
    if (!totpSecret) throw new Error(`${base} 要求兩步驟驗證:請設定 ADMIN_TOTP_SECRET`)
    await codeInput.fill(totp(totpSecret))
    await page.click('button[type="submit"]')
  }
  await page.waitForURL((u) => !u.pathname.includes('login'), { timeout: 15000 })

  for (const [path, label] of pages) {
    await page.goto(base + path, { waitUntil: 'networkidle' })
    const heading = (await page.locator('h1, h2').first().textContent().catch(() => '')) ?? ''
    const landed = new URL(page.url()).pathname
    console.log(`  ${path.padEnd(16)} ${heading.trim().slice(0, 20)}`)
    if (heading.trim() === '') errors.push(`${base}${path} :: 頁面沒有標題(可能是白畫面)`)
    // 被導走(例如強制 2FA 導到設定頁)時標題照樣存在 —— 不檢查落點的話,整輪會假性通過。
    if (landed !== path) errors.push(`${base}${path} :: 被導到 ${landed}(${label} 沒有真的被測到)`)
  }

  await ctx.close()
}

const browser = await chromium.launch()

if (process.env.ADMIN_URL) {
  console.log('== 管理後台')
  await sweep(browser, {
    base: process.env.ADMIN_URL,
    user: process.env.ADMIN_USER,
    password: process.env.ADMIN_PASSWORD,
    totpSecret: process.env.ADMIN_TOTP_SECRET,
    pages: ADMIN_PAGES,
    userSelector: 'input[type="text"]',
  })
}

if (process.env.MEMBER_URL) {
  console.log('== 會員自助')
  await sweep(browser, {
    base: process.env.MEMBER_URL,
    user: process.env.MEMBER_USER,
    password: process.env.MEMBER_PASSWORD,
    pages: MEMBER_PAGES,
    userSelector: 'input[type="email"]',
  })
}

await browser.close()

console.log(`\nconsole errors: ${errors.length}`)
errors.slice(0, 10).forEach((e) => console.log('  ' + e))
process.exit(errors.length ? 1 : 0)
