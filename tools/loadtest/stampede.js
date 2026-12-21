// 快照過期風暴:同一把金鑰大量併發,跑過好幾個快照 TTL(60–75 秒),看 dbap 的 fallback 次數。
//
// 打的是 GET /v1/jobs/<不存在的 id>:會走完「限流 → 金鑰驗證(快照 / fallback)」整條資格路徑,
// 但不跑功能、不計量、不產生帳單 —— 專門量資格快取這一段。預期每次都是 404 job_not_found。
//
//   VUS=100 DURATION=3m API_URL=... API_KEY=... k6 run stampede.js
//
// 看結果(README):同一段時間 dbap 收到的 /internal/entitlements/by-key 次數應約等於
// 「跑的秒數 / 60」(每次快照到期一次),而不是跟 VU 數成正比。
import http from 'k6/http'
import { check } from 'k6'
import { API_URL, headers } from './lib.js'

// 這支腳本的「正常」就是 404(找不到工作 = 資格檢查已通過);讓 k6 把 404 當成預期回應。
http.setResponseCallback(http.expectedStatuses(404))

export const options = {
  vus: Number(__ENV.VUS || 100),
  duration: __ENV.DURATION || '3m',
  thresholds: {
    // 資格路徑本身要快:快照命中時 p95 < 100ms;風暴時也不該拖垮(p99 < 1.5s,singleflight 最多等 1 秒)。
    'http_req_duration{expected_response:true}': ['p(95)<100', 'p(99)<1500'],
    http_req_failed: ['rate<0.01'],
    checks: ['rate>0.99'],
  },
}

export function setup() {
  headers()
}

export default function () {
  const res = http.get(`${API_URL}/v1/jobs/00000000-0000-0000-0000-000000000000`, {
    headers: headers(),
    tags: { name: 'GET /v1/jobs/{missing}' },
  })
  check(res, {
    '404 job_not_found(資格路徑通過)': (r) => r.status === 404,
    '沒有 503(dbap 沒被打爆)': (r) => r.status !== 503,
  })
}
