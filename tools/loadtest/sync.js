// 同步功能吞吐:固定到達率打 POST /v1/echo,量 p95 延遲與錯誤率。
//   RATE=50 DURATION=2m API_URL=... API_KEY=... k6 run sync.js
import http from 'k6/http'
import { check } from 'k6'
import { API_URL, headers } from './lib.js'

const MAX_VUS = Number(__ENV.MAX_VUS || 300)

export const options = {
  scenarios: {
    steady: {
      executor: 'constant-arrival-rate',
      rate: Number(__ENV.RATE || 50),
      timeUnit: '1s',
      duration: __ENV.DURATION || '1m',
      preAllocatedVUs: Math.min(50, MAX_VUS),
      maxVUs: MAX_VUS,
    },
  },
  thresholds: {
    // 驗收門檻(ROADMAP 壓測):p95 < 300ms、錯誤率 < 1%。
    http_req_failed: ['rate<0.01'],
    'http_req_duration{expected_response:true}': ['p(95)<300'],
    checks: ['rate>0.99'],
  },
}

export function setup() {
  headers()
}

export default function () {
  const res = http.post(`${API_URL}/v1/echo`, JSON.stringify({ text: 'load test payload 壓測' }), { headers: headers() })
  check(res, {
    '200': (r) => r.status === 200,
    '沒有被限流(若出現 429,先調高壓測環境的 V1_*_RATE_PER_MIN)': (r) => r.status !== 429,
  })
}
