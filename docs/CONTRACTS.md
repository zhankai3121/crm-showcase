# 契約與資料表(CONTRACTS) — MySQL

> dbap 與 api 之間的介面契約 + dbap 擁有的資料表。兩位開發者動工前先一起 review、定案。

---

## 0. 原則

- **dbap 是唯一的 DB 寫入權威**,也是 schema 擁有者(migration / seeder 都在 dbap)。
- **api 不直接寫業務資料**,只透過下面三個契約跟 dbap 互動;api 只寫 Redis(即時計數)。
- **MySQL 8 = source of truth;Redis = dbap 寫、api 讀的快取 + 即時計數器。** 字元集 utf8mb4。
- 影響金流 / 訂閱 / 權益的寫入一律經 dbap。**金額一律用 `DECIMAL`(精確小數,絕不用 `float`)**,
  每筆帶 `currency` 欄位,保留**多幣別彈性**(TWD / USD…)。
  → 鐵則6「避免浮點誤差」在本專案 = **用 DECIMAL**,不再強制整數最小單位(單價可低到每字 < 1 分,需小數)。
- JSON 欄位用 MySQL 原生 `JSON`(Laravel `$table->json()`)。

---

## 1. 核心資料表(dbap 擁有)

> 重點欄位;共用的 `id (bigint, PK)`、`created_at`、`updated_at` 省略。要轉成 Laravel migration 可直接照此生成。

### members — 會員 / 客戶(CRM)
| 欄位 | 型別 | 說明 |
|---|---|---|
| name | string | |
| email | string, unique | |
| company | string, null | |
| status | enum | lead / active / suspended / churned |
| tax_id | string, null | 統一編號(B2B 發票) |
| invoice_type | enum | b2c / b2b |
| carrier_type | enum | none / mobile / natural_person / donate(B2C 電子發票載具) |
| carrier_code | string, null | 載具條碼或愛心捐贈碼 |
| tags | json, null | 分群 |
| notes | text, null | |

### member_activities — 會員時間軸 / 溝通紀錄 ⭐新增
| 欄位 | 型別 | 說明 |
|---|---|---|
| member_id | FK members | |
| actor_id | FK agents, null | 誰做的(系統事件為 null) |
| type | enum | status_change / note / email / subscription / billing |
| summary | string | 顯示用一行摘要 |
| meta | json, null | 細節(舊值/新值等) |

> 客戶詳情頁的「活動流」靠這張。

### member_broker_accounts — 會員 ↔ Google 登入身分
| 欄位 | 型別 | 說明 |
|---|---|---|
| member_id | FK members, unique | cascadeOnDelete;一位會員最多綁一個身分 |
| sub | string, unique | OAuth broker 的使用者識別(UUID);不存 email / 名字 |

> 「使用 Google 登入」經自架 OAuth broker(OIDC,只接 Google;原始碼不在本 repo)。綁定規則在
> `App\Support\Broker\MemberAccountResolver`:只認已綁定的身分;**不以 email 自動綁定、不自動建立會員**
> (members 沒有 email 驗證欄位,會員由後台開立)——既有會員要先用密碼登入,在總覽頁綁定。
> 設定見 `apps/dbap/config/broker.php`(`BROKER_*`,任一沒填 = 功能關閉)。

### plans — 方案 / 訂閱層級
| 欄位 | 型別 | 說明 |
|---|---|---|
| code | string, unique | e.g. `basic` / `pro` |
| name | string | |
| description | text, null | 顯示給會員的服務說明 |
| price_monthly | decimal(12,2) | 月費(金額,搭配 currency) |
| currency | string | ISO 4217,預設 `TWD`(支援多幣別) |
| status | enum | active / archived |
| is_public | boolean | 預設 `true`;`active` 且 `is_public=true` 才會上架至會員端 `/member/plans` 開放自助訂閱 |

### features — 功能 / 整合 註冊表(通用,可插拔)
| 欄位 | 型別 | 說明 |
|---|---|---|
| code | string, unique | 模組代碼(每個外部 API 整合一個 feature) |
| name | string | |
| unit | enum | characters / minutes / requests / one_time(計量單位) |
| mode | enum | sync / async(快功能 / 慢功能) |
| status | enum | active / disabled / beta |
| manifest | json | 由 api 同步來:版本、input/output schema、cost_weight(見 §2.3) |

### plan_feature_quotas — 方案 ↔ 功能(存取與配額,混合計費核心)
| 欄位 | 型別 | 說明 |
|---|---|---|
| plan_id | FK plans | |
| feature_id | FK features | |
| included_quota | bigint, null | 月費內含單位數;null = 無限內含 |
| overage_unit_price | decimal(12,6), null | 超量單價(每單位,可低到每字 < 1 分);null = 不允許超量(硬上限) |
| overage_block_size | int | 超量以 N 單位計價(如每 10000 字),預設 1 |
| overage_cap | bigint, null | 超量上限:included 之上還能再超量的單位數;null = 無上限。硬上限 = included_quota + overage_cap(api 據此擋 402) |
| rate_limit_per_min | int, null | 此方案此功能的每分鐘上限 |

> 「這列存在」= 此方案允許此功能。混合計費 = `included_quota` 免費額度 + 超過走 `overage_unit_price`。
> 唯一鍵:(plan_id, feature_id)。

### subscriptions — 訂閱
| 欄位 | 型別 | 說明 |
|---|---|---|
| member_id | FK members | |
| plan_id | FK | |
| scheduled_plan_id | FK plans, null | 預約下期生效之降級目標方案 |
| status | enum | trialing / active / past_due / canceled / suspended |
| current_period_start | timestamp | 配額重置依此 |
| current_period_end | timestamp | |
| gateway | enum | ecpay / newebpay / manual / mock |
| gateway_subscription_ref | string, null | 定期定額 ref |
| card_brand / card_last4 / card_exp | string, null | 綁定卡片品牌 / 末四碼 / 有效期限(顯示用,不存卡號) |
| canceled_at | timestamp, null | |
| cancel_at_period_end | boolean | 期末取消預約(保留服務至 current_period_end,關帳時終止不續扣) |
| delinquent_at | timestamp, null | 因欠費被系統轉 past_due / suspended 的時間(§6.4) |
| trial_ended_at | timestamp, null | 試用轉正邊界;此前的用量不計費(§6.5) |

### api_keys — 訂閱戶呼叫 api 的金鑰
| 欄位 | 型別 | 說明 |
|---|---|---|
| member_id | FK members | |
| subscription_id | FK | 此 key 計費歸屬 |
| name | string | 標籤 |
| key_prefix | string | 顯示用前綴(如 `sk_live_ab12`) |
| key_hash | string, unique | **只存雜湊,不存明文** |
| status | enum | active / revoked |
| last_used_at | timestamp, null | |
| expires_at | timestamp, null | 到期時間;null = 不過期。輪換時舊鑰設為「現在 + 寬限」 |

### usage_records — 用量明細(計費 source of truth)
| 欄位 | 型別 | 說明 |
|---|---|---|
| api_key_id | FK | |
| subscription_id | FK | |
| feature_id | FK | |
| units | bigint | 字數或秒數 |
| status | enum | success / failed(failed 通常不計費,留紀錄) |
| external_ref | string, null | 外部 API 的 request/job id |
| idempotency_key | string, unique | api 產生,防重複計入 |
| occurred_at | timestamp | |

> index:(subscription_id, occurred_at)。

### invoices — 帳單 / 發票
| 欄位 | 型別 | 說明 |
|---|---|---|
| subscription_id | FK | |
| period_start / period_end | timestamp | |
| flat_amount / overage_amount / total_amount | decimal(12,2) | 月費 / 超量 / 合計(搭配 currency) |
| refunded_amount | decimal(12,2) | 累計退款金額(DB CHECK `0 <= refunded_amount <= total_amount`) |
| currency | string | |
| status | enum | draft / issued / paid / void |
| gateway_invoice_ref | string, null | |
| einvoice_number | string, null | 電子發票號碼 |
| einvoice_status | enum | none / issued / voided / credited |
| einvoice_allowance_number | string, null | 部分退款折讓單號(mock 格式 `AL` + 8 碼) |
| issued_at | timestamp, null | |
| refunded_at / refund_reason | timestamp / string, null | 最後一次退款時間與原因 |

> 唯一鍵:**(subscription_id, period_start)** — 防同一期重複開帳(見 §6)。

### whitelist — IP 白名單(綁 api_key,可選)
| 欄位 | 型別 | 說明 |
|---|---|---|
| api_key_id | FK | |
| ip_cidr | string | |

### anomaly_events — 異常事件(#9)
| 欄位 | 型別 | 說明 |
|---|---|---|
| api_key_id | FK, null | |
| type | enum | spike / multi_ip / high_error / geo |
| severity | enum | info / warning / critical |
| detail | json | |
| resolved_at | timestamp, null | |

> `AnomalyDetector`(排程 `anomaly:scan` 每小時)產出,同金鑰同類型 cooldown 內去重。門檻見 `services.anomaly.*`。
> 後台:`GET /admin/anomalies`(篩 type/severity/resolved)+ `POST /admin/anomalies/{id}/resolve`;儀表板顯示未解決。
> **已實作**:`high_error`(短窗失敗率)、`spike`(近 24h 用量 vs 前 baseline 天日均)、
> `multi_ip`(短窗不重複來源 IP 數;api 回報帶 `ip` → `usage_records.ip_address`)。
> **待補**:`geo` 需 IP 對地理位置(GeoIP DB,外部相依)。

### audit_logs — 操作稽核(管理員動作)
| 欄位 | 型別 | 說明 |
|---|---|---|
| actor_id | FK agents | |
| action | string | e.g. `subscription.cancel` |
| target_type / target_id | string / bigint | |
| meta | json | |

> **功能專屬資料表**:某些外部 API 模組可能需要自己的資料表(如知識庫、媒體產物、向量索引…)。這類表**非通用核心**,
> 接通該模組時再於 dbap 建 migration(鐵則 §7:schema 變更只在 dbap)。通用核心不含任何功能專屬表。

### agents — 後台管理員 / 操作人員(front 經 Sanctum 認證)
> 把 Laravel 預設 `users` 表**改名為 `agents`**(staff,操作後台的人)。
> 命名原則:**會員(訂閱戶)= `members`,後台人員 = `agents`**,兩者分離,別共用一張表。

### RBAC — 用套件,不要自建 ⭐
裝 **spatie/laravel-permission**,它自帶 `roles` / `permissions` / `model_has_roles` /
`model_has_permissions` / `role_has_permissions` 等表。角色:`owner` / `support` / `billing`。

### notification_logs — 發信紀錄(#11)
| 欄位 | 型別 | 說明 |
|---|---|---|
| member_id | FK members, null | 收件會員(nullOnDelete) |
| email | string | 寄送當下收件地址(去正規化留痕) |
| channel | string | 目前只有 `email` |
| event | string | e.g. `invoice.issued` / `subscription.dunning_suspend` / `member.password_reset` |
| subject | string | |
| status | enum | sent / failed |
| error | text, null | 失敗原因 |
| meta | json, null | |
| sent_at | timestamp, null | 成功寄出時間 |

> 由 `NotificationService::notifyMember` 派工 `SendMemberNotification`(非同步)寄送 + 落地。
> 總開關 `NOTIFY_EMAIL_ENABLED`;傳輸走 `MAIL_MAILER`(dev 預設 log)。已接事件:
> 帳單開立、催繳三態(past_due / suspend / restore)、重置密碼臨時密碼、API key 發行。

### payment_transactions — 金流結帳單 / 交易紀錄
| 欄位 | 型別 | 說明 |
|---|---|---|
| merchant_trade_no | string(64), unique | 我方商戶訂單編號(對應綠界 MerchantTradeNo) |
| gateway | enum | ecpay / newebpay / mock |
| type | enum | subscribe / invoice_pay / recurring / upgrade / card_update |
| status | enum | pending / paid / failed / canceled |
| member_id | FK members | cascadeOnDelete |
| plan_id | FK plans, null | nullOnDelete |
| subscription_id | FK subscriptions, null | nullOnDelete |
| invoice_id | FK invoices, null | nullOnDelete |
| amount | decimal(12,2) | DB CHECK `amount >= 0` |
| currency | string(10) | ISO 4217,預設 `TWD` |
| gateway_trade_no | string(128), null, unique | 閘道端交易編號 |
| gateway_subscription_ref | string(128), null | 定期定額授權編號 |
| failure_reason | string(255), null | 失敗原因 |
| paid_at | timestamp, null | 入帳時間 |
| meta | json, null | 擴充資訊 |

### payment_webhook_events — 金流 Webhook 冪等與稽核表
| 欄位 | 型別 | 說明 |
|---|---|---|
| gateway | string(32) | 閘道代碼 |
| event_id | string(128) | 閘道端事件唯一編號 |
| event_type | string(64) | `checkout.paid` / `checkout.failed` / `recurring.paid` / `recurring.failed` / `subscription.canceled` |
| merchant_trade_no | string(64), null | 對應結帳單 |
| signature_valid | boolean | 簽章驗證是否通過 |
| status | enum | processed / ignored_duplicate / rejected_signature / failed |
| payload | json | 原始封包 |
| error | text, null | 錯誤訊息 |
| processed_at | timestamp, null | 處理時間 |

> 唯一鍵:**(gateway, event_id)** — DB 層保證同事件重送不重複入帳。
> 假金流開關由 `PAYMENT_MOCK_ENABLED`(預設 `false`)控制,關閉時假收銀台、模擬器與 `POST /webhooks/payment/mock` 一律回 404。

### (後續)subscription_events
- `subscription_events`(升降級 / 暫停歷史)— 後續;MVP 先靠 `audit_logs`。

---

## 2. 契約:dbap ↔ api(三個交互)

內部呼叫一律帶 header:`X-Internal-Token: <shared-secret>`(api↔dbap,不對外)。

### 2.1 查資格(Entitlement Check)

**主路徑 — Redis 快照(api 直接讀,熱路徑不打 dbap)**
- Key:`ent:{key_hash}`(String 存 JSON),TTL **`60s` + 0–15 秒抖動**(避免一批金鑰同秒過期),**dbap 在訂閱/方案/權益變動時寫入**。
- 只放「規則」,不放即時用量:

```json
{
  "api_key_id": 123, "member_id": 45, "subscription_id": 678,
  "status": "active",
  "period": { "start": "2026-06-01T00:00:00Z", "end": "2026-07-01T00:00:00Z" },
  "features": {
    "feature_a": { "allowed": true, "unit": "characters", "rate_limit_per_min": 60, "included_quota": 100000, "overage_allowed": true, "overage_cap": 500000 },
    "feature_b": { "allowed": true, "unit": "minutes",    "rate_limit_per_min": 20, "included_quota": 300,    "overage_allowed": false, "overage_cap": null }
  },
  "ip_whitelist": ["1.2.3.0/24"],
  "expires_at": null
}
```

> `expires_at`:金鑰到期時間(ISO 8601,null = 不過期)。**過期的金鑰照樣有快照**,api 依此回
> `401 api_key_expired`(比「金鑰無效」清楚),快照也順便當負快取。
>
> `status` 是**有效狀態**,不一定等於 `subscriptions.status`:**會員被停權 / 流失**
> (`members.status` ∈ `Member::API_BLOCKED_STATUSES` = suspended / churned)時一律回 `suspended`,
> 訂閱狀態本身仍原樣存在 DB。`lead`(DB 預設值)與 `active` 照常放行。
> 停權會員手上的金鑰必須當場失效,否則用量與計費會繼續累積。

**即時用量計數(api 自己維護)**
- Key:`use:{subscription_id}:{feature}:{period_start}`(整數),**api 每次成功後 `INCRBY units`**。
- TTL:設到本期結束 + buffer;換期(period_start 變)自動換新 key。

**Fallback — dbap HTTP(快取 miss 或需授權性確認)**
```
GET /internal/entitlements/by-key   Header: X-Internal-Token   Query: key_hash=<hash>
→ 200 回上面那份快照 JSON,且 dbap 順手回寫 Redis ent:{key_hash}
→ 404 key 不存在 / 已撤銷
```

> **金鑰雜湊算法(兩 app 必須一致)**:`key_hash = sha256(明文)` 的 **hex 字串**。
> api 收到訂閱戶帶的明文 key,自己算 `hash('sha256', $plain)` 當作 `ent:{key_hash}` 的 key、
> 與 fallback 的 `key_hash` query。dbap 建立金鑰時只存這個 hash(鐵則3,明文僅顯示一次)。
> 明文格式 `sk_live_<32 random>`;`key_prefix` 取前 12 字供顯示。

**快照過期風暴(singleflight)**:api miss 時先 `SET ent:lock:{key_hash} 1 NX EX 3`。
搶到鎖的去打 fallback(查完 DEL 鎖);沒搶到的每 50 ms 重讀快照、最多 1 秒,等不到才自己打 fallback。

**api 每次請求的資格判斷流程**
```
0. 每 IP 粗粒度限流(v1-ip,預設 600/分)→ body ≤ 1 MB(否則 413)
1. snapshot = redis.get("ent:"+key_hash) or dbap.fallback(key_hash)(miss 走 singleflight)
2. 檢查 status ∈ {active, trialing, past_due}(§6.4:寬限期內的 past_due 仍可用)、
   feature.allowed、IP 在 ip_whitelist(狀態與白名單都在 api 中介層檢查 → 對所有 v1 路由生效)
2.5 每把金鑰限流(v1-key,預設 600/分,所有功能合計)
2.6 輸入依 manifest input_schema 驗證(不合 → 422 invalid_input,不計量、不佔配額)
3. 檢查方案的每功能 rate limit(rl: key)
4. 硬上限(單位)= 不允許超量 ? included_quota
                 : (overage_cap 有值 ? included_quota + overage_cap : 無限)
   原子預留(INCRBY)後,total > 硬上限 → 回退並擋下 → 402;否則放行(超量部分計費)
5. 呼叫功能(快=同步、慢=入 queue）
6. 成功後:redis.INCRBY 計數器;產 usage_record 排入回報批次(§2.2)
```

### 2.2 用量回報(Usage Reporting)
即時配額用 Redis 計數器(上面)。**計費依據**:api 批次回報、**由 dbap 寫入** `usage_records`。
```
POST /internal/usage/batch   Header: X-Internal-Token
Body:
{ "records": [
  { "idempotency_key": "uuid-v4", "api_key_id": 123, "subscription_id": 678,
    "feature": "feature_a", "units": 1200, "status": "success",
    "external_ref": "job_abc", "ip": "1.2.3.4", "occurred_at": "2026-06-18T10:00:00Z" }
]}
→ 200 { "accepted": 1, "duplicated": 0 }
```
- dbap 以 `idempotency_key` upsert(重送不重複計)。
- dbap 交叉驗 `api_key_id` 歸屬(H3);`ip` 為來源 IP(選填),落地 `usage_records.ip_address` 供 multi_ip 偵測。
- 節奏:api 每分鐘 flush(每批最多 500 筆)。失敗呼叫 `status=failed`,預設不計費。
- **可靠佇列**:api 端 `usage:pending → LMOVE → usage:processing`,dbap 回 2xx 才移除;中斷殘留下一輪自動搬回。

**本期已落地用量(計數器重建用)**
```
GET /internal/usage/period-total   Header: X-Internal-Token
Query: subscription_id=678&feature=feature_a&period_start=2026-06-01T00:00:00Z
→ 200 { "units": 1200 }   # 只算 status=success、occurred_at >= period_start;未知功能回 0
```
- api 的 `use:*` 計數器**新建**時(新的一期、或 Redis 遺失後)呼叫一次,以回傳值為底再往上加。
  dbap 不可用 → 不補底數、照常放行(寧可少擋,不要擋錯)。
- 已知誤差:api 尚未 flush 的用量(≤ 約 1 分鐘)與執行中的 async 工作不在底數內。

### 2.3 功能註冊(Feature Registry / Manifest)
每個 api 整合模組宣告 manifest;dbap 同步進 `features`。**api 是功能定義來源**,dbap 存下來、
管理員在上面設定計價/配額。
```
GET /internal/features/manifest   (api 提供)
→ 200
[
  { "code": "feature_a", "name": "Sample Feature", "version": "1.0.0",
    "unit": "characters", "mode": "async", "cost_weight": 1.0,
    "input_schema":  { "type":"object", "properties":{ "text":{"type":"string"} }, "required":["text"] },
    "output_schema": { "type":"object", "properties":{ "result_url":{"type":"string"} } } }
]
```
- dbap 依 `code` upsert。新增整合 = api 多一模組 + manifest 多一筆,dbap / front 不改碼。

---

## 3. Redis Key 一覽

| Key | 寫入者 | 用途 | TTL |
|---|---|---|---|
| `ent:{key_hash}` | dbap | 權益快照(規則) | 60s |
| `use:{sub_id}:{feature}:{period_start}` | api | 本期用量計數 | 至期末+buffer |
| `rl:{api_key_id}:{feature}` | api | rate limit 視窗 | 視窗長度 |
| `ent:lock:{key_hash}` | api | 快照 miss 時的 singleflight 鎖 | 3s |

> **實作契約(兩 app 必須一致)**:上表三類 key 是 dbap↔api 共享,**不可帶 Laravel 預設的每-app 前綴**
> (預設前綴由 `APP_NAME` 推導,兩個 app 不同就會 miss)。
> 作法:兩個 app 都在 `config/database.php` 的 `redis` 加一條 **`shared` 連線**,該連線
> `'options' => ['prefix' => '']`(空前綴 → key 為字面值),並指向**同一個 redis DB**
> (`REDIS_SHARED_DB`,預設 `0`)。dbap 寫快照/api 讀快照與計數,**一律走 `Redis::connection('shared')`**。
> 其餘 cache / queue / horizon / session 保留各自前綴以隔離兩個 app。

---

## 4. api 對訂閱戶的對外回應約定(公開 API)

| 狀況 | HTTP |
|---|---|
| API key 無效 | 401(`missing_api_key` / `invalid_api_key`) |
| API key 已到期 | 401(`api_key_expired`) |
| 功能不在方案內 / IP 不在白名單 | 403 |
| 配額用盡且不允許超量 | 402 |
| 請求內容超過 1 MB | 413(`payload_too_large`) |
| 輸入不符合功能的 `input_schema` / 非合法 JSON | 422(`invalid_input`,附 `details`) |
| 超過 rate limit(每 IP / 每金鑰 / 方案每功能) | 429(`rate_limited`,帶 `Retry-After`) |
| 控制平面(dbap)暫時不可用 | 503(`upstream_unavailable`,帶 `Retry-After`) |
| 快功能成功 | 200(直接回結果) |
| 慢功能受理 | 202(回 `{ "job_id": "..." }`) |
| 查非同步結果 | `GET /v1/jobs/{job_id}` → `{ status, result_url? }` |

公開端點:`POST /v1/{feature}`(`{feature}` = 模組代碼),版本前綴 `v1`。

**錯誤回應形狀**(所有 4xx/5xx 一致):

```json
{ "error": "quota_exceeded", "message": "本期配額(含超量上限)已用盡。", "request_id": "01JQ8X..." }
```

- `error`:穩定代碼,程式判斷用(型別已凍結為字串;要改成物件得開 `/v2`)。
  代碼字典在 `apps/api/app/Support/V1Error.php`。
- `message`:可直接顯示給人看的句子。
- `request_id`:對應後端日誌(回應也帶 `X-Request-Id` 標頭)。回報問題時附上它就查得到那一次請求。
- `details`(選填,加法欄位):目前只有 `invalid_input` 帶,格式 `[{ "path": "/text", "message": "..." }]`。
- 未預期的例外一律回 `server_error` + 500,**不吐**檔案路徑 / 堆疊 / SQL(04-後端 BE-43)。

---

## 5. Seed(開發用種子)

只種「平台外殼」(不綁任何功能):
- RBAC 角色 + 1 個 owner(預設帳號 `admin` / `password`,首次登入強制設定自己帳密)
- 權限目錄(`permissions:sync`,owner 全持有)
- 系統設定預設值(report webhook 開關等)

> 功能、方案、訂閱、金鑰等示範資料**不種**;接通外部 API 模組後再補。

---

## 6. 開帳與週期推進(dbap 內部排程 / 計費邏輯)

> invoice 檢視是 MVP,但帳單從哪來、週期誰推進、配額何時重置 —— 這支邏輯定在這。
> **全在 dbap 跑**(唯一 DB 寫入權威)。api 不碰。

### 6.1 觸發方式(兩條,同一支邏輯)
- **自動**:dbap Laravel scheduler 每日跑 `billing:close-due`,撈出 `current_period_end <= now()`
  且 `status ∈ (active, past_due, trialing)` 的訂閱,逐筆關帳(trialing 走 §6.5 轉正,不開帳)。
- **手動(MVP 必備)**:front 按鈕 → `POST /admin/subscriptions/{id}/close-period`(Sanctum)→ 對單筆跑同一支。
  > MVP 計費「先做檢視 + 手動處置」,自動排程可後補,但邏輯先寫好。

### 6.2 關帳單筆流程(close-period)
```
1. 聚合本期用量:usage_records where subscription_id=? and status='success'
                 and occurred_at ∈ [period_start, period_end),按 feature 加總 units。
2. 算超量(每 feature):
     overage_units = max(0, used - included_quota)
     if overage_units>0 且 overage_allowed:
         blocks = ceil(overage_units / overage_block_size)
         fee   += blocks * overage_unit_price        # DECIMAL,不可超量則此 feature 跳過(硬上限本就在 api 擋)
3. 生 invoice(冪等,唯一鍵 subscription_id+period_start):
     flat_amount   = plan.price_monthly
     overage_amount= Σ fee
     total_amount  = flat + overage
     currency      = plan.currency
     status        = draft        # MVP 由管理員手動 issue / 標記已付
4. 推進週期(寫回 subscriptions):
     current_period_start = 舊 current_period_end
     current_period_end   = 舊 end + 1 month
5. 重置配額:Redis 計數 key 是 use:{sub}:{feature}:{period_start},period_start 一變即換新 key,
            舊 key 自然過期 → 不需手動清。dbap 同時回寫新的 ent:{key_hash} 快照(規則不變則內容同,僅刷新)。
6. 留痕:寫 audit_log(action=`subscription.close_period`)+ member_activity(type=`billing`)。
```

### 6.3 邊界
- **冪等**:invoice (subscription_id, period_start) 唯一鍵擋重開;手動 + 自動撞期也安全。
- **失敗用量**:`status='failed'` 不納入聚合(鐵則5),但仍在 usage_records 可查。
- **多幣別**:同一訂閱整期用 `plan.currency`;跨幣別換算不在 MVP。

### 6.4 催繳(dunning)
> 帳單目前手動收款(金流未接);催繳靠「已開立未付帳單 + 寬限期」自動推進訂閱狀態。全在 dbap。

- `subscriptions.delinquent_at`:非 null = 因欠費被系統轉 past_due/suspended。用以區分**催繳停權**與**管理員手動停權**,只有前者付清後自動復權。
- **未付 = 已開立(`issued`)**。`draft` 是管理員還沒開給客戶的帳,**不算欠費**
  (舊規則把 draft 也算進去,加上寬限 0,等於每月關帳當下全體停權)。
- **寬限期**:`BILLING_DUNNING_GRACE_DAYS`(預設 `7`),**自 `issued_at` 起算**(舊資料無 `issued_at` 退回 `period_end`)。
- **評估規則**(`BillingService::evaluateDunning`,每筆訂閱):
  - 有已開立未付帳單,最舊者 `issued_at + grace` 已過 → `suspended`(api 立即擋);寬限內 → `past_due`(**api 仍可用**,快照視為 live)。
  - 無已開立未付帳單且曾欠費 → 復權:`active` + 清 `delinquent_at`。
- **觸發點**:關帳後(只做復權判斷)、標記帳單已付 / 作廢後、每日排程 `billing:dunning`。
  帳單開立當下不評估 → 隔日排程轉 past_due(= 付款提醒信),期限到才停權。
- **手動覆寫**:管理員 `resume` 一併清 `delinquent_at`(否則後續付款事件會誤判)。

### 6.5 試用轉正(trialing → active)
- `closePeriod()` 遇到 `trialing`:**不開帳**,狀態轉 `active`、`trial_ended_at` = 試用結束邊界
  (到期 = 原 `current_period_end`;管理員 `force` 提前轉正 = 當下),新週期從邊界起算一個月。
- **試用期用量永遠不計費**:關帳聚合一律加 `occurred_at >= trial_ended_at`(含轉正後才送達的遲到回報)。
- 留痕:audit `subscription.trial_converted`、活動流、會員通知 `subscription.trial_converted`。
- 手動關帳端點對試用訂閱回 `200 { closed: true, converted: true, invoice: null }`。

---

## 7. 延後定案(等真接外部服務再補,先不硬定)

> 依決策:現階段**不**深定 api↔外部服務的對應與產物儲存,等真的串第一個模組那刻再回來補本節。

- **api ↔ 外部服務對應**:各模組的請求參數對應、計量演算法、`sync` 直接回結果 vs manifest 宣告的
  `async` 取捨 —— 接通該模組時定案。
- **產物儲存(object storage)**:`result_url`、模組產物、發票檔要落地何處
  (MinIO / S3 / 本機磁碟)—— 接第一個需要產物儲存的模組時一起決定,屆時再加進 docker-compose。
- **功能專屬資料表**:若模組需要(見 §1 功能專屬資料表),接通時再建 migration。
