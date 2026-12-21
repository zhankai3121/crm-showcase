// 非同步功能:POST /v1/echo_async 拿 job_id → 輪詢 /v1/jobs/{id} 直到 done,量「受理到完成」的時間。
//   VUS=20 DURATION=2m API_URL=... API_KEY=... k6 run async.js
import http from 'k6/http'
import { check, sleep } from 'k6'
import { Trend, Rate } from 'k6/metrics'
import { API_URL, headers } from './lib.js'

const turnaround = new Trend('job_turnaround', true)
const jobFailed = new Rate('job_failed')

export const options = {
  vus: Number(__ENV.VUS || 20),
  duration: __ENV.DURATION || '1m',
  thresholds: {
    // 驗收門檻:202 受理 → done 的 p95 < 5s;工作失敗率 < 1%。
    job_turnaround: ['p(95)<5000'],
    job_failed: ['rate<0.01'],
    http_req_failed: ['rate<0.01'],
  },
}

export function setup() {
  headers()
}

export default function () {
  const started = Date.now()
  const res = http.post(`${API_URL}/v1/echo_async`, JSON.stringify({ text: 'async load test' }), { headers: headers() })
  if (!check(res, { '202 受理': (r) => r.status === 202 })) return

  const jobId = res.json('job_id')
  const deadline = started + 30_000
  let wait = 0.2
  while (Date.now() < deadline) {
    sleep(wait)
    const poll = http.get(`${API_URL}/v1/jobs/${jobId}`, { headers: headers(), tags: { name: 'GET /v1/jobs/{id}' } })
    const status = poll.status === 200 ? poll.json('status') : null
    if (status === 'done' || status === 'failed') {
      turnaround.add(Date.now() - started)
      jobFailed.add(status === 'failed')
      return
    }
    wait = Math.min(wait * 2, 2)
  }
  jobFailed.add(true) // 30 秒還沒完成,算失敗
}
