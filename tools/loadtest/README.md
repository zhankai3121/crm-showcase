# 壓測(k6)

三支腳本,各量一件事:

| 腳本 | 量什麼 | 驗收門檻 |
|---|---|---|
| `sync.js` | 同步功能吞吐:固定每秒 N 個 `POST /v1/echo` | p95 < 300 ms、錯誤率 < 1% |
| `async.js` | 非同步:`202` 受理 → 輪詢到 `done` 的時間 | p95 < 5 s、工作失敗率 < 1% |
| `stampede.js` | 快照過期風暴:同一把金鑰大量併發跑過好幾個快照 TTL | 資格路徑 p95 < 100 ms、p99 < 1.5 s、零 503;dbap fallback 次數 ≈ 秒數 / 60 |

門檻寫在腳本的 `thresholds`,**任一沒過 k6 會以非零結束**,可以直接放進流水線。

## 1. 先準備(不要跳過)

1. **打正式映像的堆疊,不要打開發環境**。開發用 compose 的 dbap / api 是 `php artisan serve`(單執行緒),
   量出來的數字沒有意義。在 staging 用 `docker-compose.prod.yml`(php-fpm + nginx)起一套。
2. **專用的壓測訂閱**:後台建一個方案(功能配額 `included_quota` 留空 = 無限、`rate_limit_per_min` 留空)、
   一個測試客戶、一筆訂閱,發一把金鑰。**不要用客戶的金鑰**——用量會照常計費。
3. **放寬對外限流**(預設每金鑰 / 每 IP 各 600 次/分,壓測會先撞到它):壓測環境的 api 設
   ```
   V1_IP_RATE_PER_MIN=100000
   V1_KEY_RATE_PER_MIN=100000
   ```
   然後重啟 api。壓完記得改回來。
4. 功能要先同步到 dbap(後台「功能 → 重新同步」),`echo` / `echo_async` 才會出現在方案裡。

## 2. 跑

不用在本機裝 k6,用官方映像:

```bash
cd tools/loadtest
export API_URL=https://staging-api.example.com API_KEY=sk_live_...

docker run --rm -i --network host -v "$PWD":/t -w /t -e API_URL -e API_KEY -e RATE=50 -e DURATION=2m grafana/k6 run sync.js
docker run --rm -i --network host -v "$PWD":/t -w /t -e API_URL -e API_KEY -e VUS=20 -e DURATION=2m grafana/k6 run async.js
docker run --rm -i --network host -v "$PWD":/t -w /t -e API_URL -e API_KEY -e VUS=100 -e DURATION=3m grafana/k6 run stampede.js
```

`RATE` 從 20 開始,每輪加倍,直到門檻沒過——前一輪就是這台機器的容量。

## 3. 看 stampede 的結果

k6 只看得到 api 這一側。要確認 singleflight 有效,數 dbap 在壓測期間收到幾次 fallback:

```bash
# 正式映像(nginx access log)
docker compose -f docker-compose.prod.yml logs --since 4m dbap-web | grep -c 'GET /internal/entitlements/by-key'
```

- **有效**:次數約等於「壓測秒數 / 60」(快照 TTL 60–75 秒,到期一次查一次)。3 分鐘 ≈ 3~4 次。
- **無效**:次數跟 VU 數同一個量級(每次到期,正在等的請求全部擠去 dbap)。
- k6 報表出現 `503`(`upstream_unavailable`)= dbap 被打到回不了。

## 4. 結果記錄

| 日期 | 環境(機器規格) | 腳本 | 參數 | p95 | 錯誤率 | 結論 |
|---|---|---|---|---|---|---|
| 2026-12-25 | 本機 WSL2 Docker Compose(dev stack: `php artisan serve` + Redis 7) | `sync.js` | `RATE=8 DURATION=15s`(121 reqs) | `18.31ms`(avg `17.79ms`) | `0.00%` | 通過門檻(p95 < 300ms、錯誤率 < 1%);正式堆疊上線後再補高併發 `php-fpm` 壓測 |
