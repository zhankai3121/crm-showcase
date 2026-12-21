/*
 * FE-40 無障礙自動檢測:對「已 build 的 SPA 產物」跑 axe-core,critical / serious 即失敗。
 *
 * 為什麼掃 dist 而不是掃開發伺服器:CI 裡沒有 dbap / mysql,而未登入時 SPA 一律導向登入頁,
 * 所以只要用最小的靜態伺服器把 dist 端出來,就能拿到真實的登入頁 DOM(含 HeroUI 產生的
 * 標籤、對比與焦點結構)。登入後的頁面需要後端,留給 08-測試 的 E2E。
 *
 * 用法:node scan.mjs <dist 目錄> [<dist 目錄> ...]
 */
import { createServer } from 'node:http'
import { readFile } from 'node:fs/promises'
import { createRequire } from 'node:module'
import path from 'node:path'
import { chromium } from 'playwright'

const require = createRequire(import.meta.url)
const AXE_PATH = require.resolve('axe-core/axe.min.js')

const MIME = {
  '.html': 'text/html; charset=utf-8',
  '.js': 'text/javascript; charset=utf-8',
  '.css': 'text/css; charset=utf-8',
  '.svg': 'image/svg+xml',
  '.png': 'image/png',
  '.ico': 'image/x-icon',
  '.json': 'application/json',
  '.woff2': 'font/woff2',
}

/** 最小 SPA 靜態伺服器:找不到檔案就回 index.html(交給前端路由)。 */
function serve(dist) {
  const server = createServer(async (req, res) => {
    const url = new URL(req.url ?? '/', 'http://127.0.0.1')
    let file = path.join(dist, path.normalize(url.pathname))
    if (!file.startsWith(dist)) file = path.join(dist, 'index.html')
    let body
    try {
      body = await readFile(file)
    } catch {
      file = path.join(dist, 'index.html')
      body = await readFile(file)
    }
    res.writeHead(200, { 'content-type': MIME[path.extname(file)] ?? 'application/octet-stream' })
    res.end(body)
  })

  return new Promise((resolve) => {
    server.listen(0, '127.0.0.1', () => resolve({ server, port: server.address().port }))
  })
}

async function scan(browser, dist) {
  const { server, port } = await serve(path.resolve(dist))
  const page = await browser.newPage()
  const consoleErrors = []
  page.on('console', (m) => m.type() === 'error' && consoleErrors.push(m.text()))

  await page.goto(`http://127.0.0.1:${port}/`, { waitUntil: 'networkidle' })
  await page.addScriptTag({ path: AXE_PATH })
  const result = await page.evaluate(async () =>
    // @ts-expect-error axe 由 addScriptTag 注入
    await window.axe.run(document, { resultTypes: ['violations'] })
  )

  await page.close()
  server.close()

  const blocking = result.violations.filter((v) => v.impact === 'critical' || v.impact === 'serious')
  return { dist, violations: result.violations, blocking, consoleErrors }
}

const dists = process.argv.slice(2)
if (dists.length === 0) {
  console.error('用法:node scan.mjs <dist 目錄> [...]')
  process.exit(2)
}

const browser = await chromium.launch()
let failed = false

for (const dist of dists) {
  const { violations, blocking } = await scan(browser, dist)
  console.log(`\n=== ${dist} ===`)
  if (violations.length === 0) console.log('axe-core:無違規')
  for (const v of violations) {
    const mark = blocking.includes(v) ? '✗' : '·'
    console.log(`${mark} [${v.impact}] ${v.id}: ${v.help}`)
    for (const n of v.nodes.slice(0, 5)) console.log(`    ${n.target.join(' ')}`)
    console.log(`    ${v.helpUrl}`)
  }
  if (blocking.length > 0) failed = true
}

await browser.close()

if (failed) {
  console.error('\nFE-40 未通過:存在 critical / serious 等級的無障礙違規。')
  process.exit(1)
}
console.log('\nFE-40 通過:無 critical / serious 違規。')
