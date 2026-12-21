# API 使用說明(給訂閱戶)

> 這份文件是給**呼叫 API 的客戶**看的。機器可讀的版本在 [`openapi.yaml`](openapi.yaml)。
> 平台內部契約(dbap ↔ api)在 `CONTRACTS.md`,客戶不需要看。

---

## 1. 快速開始

```bash
curl -X POST https://<你的 API 網域>/v1/echo \
  -H "Authorization: Bearer <你的 API 金鑰>" \
  -H "Content-Type: application/json" \
  -d '{"text": "hello"}'
# → 200 {"result":"hello"}
```

- 每個功能一個端點:`POST /v1/{feature}`,`{feature}` 是功能代碼(在會員後台的方案內容裡看得到)。
- 請求與回應都是 JSON(`Content-Type: application/json`)。

## 2. 認證

兩種帶法擇一:

```
Authorization: Bearer <你的 API 金鑰>
X-Api-Key: <你的 API 金鑰>
```

- 金鑰在**會員後台 → API 金鑰**建立。**明文只顯示一次**,平台只存雜湊,遺失無法找回,只能撤銷後重建。
- 每個生效中的訂閱最多 5 把使用中的金鑰。建議每個環境(正式 / 測試 / CI)各用一把,出事時只撤那一把。
- 金鑰可能有**到期日**(管理員輪換金鑰時,舊金鑰會在寬限期後到期)。到期後回 `401 api_key_expired`。
- 金鑰可以綁 **IP 白名單**(請聯絡我們設定);設定後,白名單外的來源一律 `403 ip_not_allowed`。

## 3. 同步與非同步功能

| 模式 | 回應 | 說明 |
|---|---|---|
| sync | `200` + 結果 | 直接回傳結果 |
| async | `202 {"job_id": "..."}` | 工作排入佇列,用 job_id 查結果 |

查非同步結果(只能查自己這把金鑰發起的工作,保留 24 小時):

```bash
curl https://<你的 API 網域>/v1/jobs/<job_id> -H "Authorization: Bearer <你的 API 金鑰>"
# → 200 {"status":"pending"}
# → 200 {"status":"done","result":{...}}
# → 200 {"status":"failed","error":"feature_failed"}
```

工作失敗時 `error` 固定是 `feature_failed`(不含內部細節,**不計費**);要查原因請附 `job_id` 聯絡我們。

建議輪詢間隔 1 秒起跳、指數退避,上限 30 秒。

## 4. 計量與配額

- 每個功能依方案計量(字數 / 分鐘 / 次數 / 一次性),**失敗的呼叫不計費**。
- 方案內含額度用完後:
  - 方案允許超量 → 照常服務,超出部分依單價計費(上限內);
  - 方案不允許超量,或已達超量上限 → `402 quota_exceeded`。
- 目前用量與**本期預估超量費**在會員後台「總覽」看得到(依已回報用量,帳單才是最終金額)。
- 單次請求內容上限 **1 MB**,超過回 `413 payload_too_large`。大型檔案請傳 URL。

## 5. 限流

三層,任一超過都回 `429 rate_limited` 並帶 `Retry-After`(秒):

| 層級 | 預設 | 用途 |
|---|---|---|
| 每個來源 IP | 600 次 / 分 | 防濫用 |
| 每把金鑰 | 600 次 / 分(所有功能合計) | 公平使用 |
| 方案的每個功能 | 依方案設定 | 保護外部服務 |

## 6. 錯誤

所有錯誤都是同一個形狀:

```json
{ "error": "quota_exceeded", "message": "本期配額(含超量上限)已用盡。", "request_id": "01JQ8X7Y..." }
```

- `error`:**穩定代碼**,程式請判斷這個,不要比對 `message`。
- `message`:給人看的說明,可能調整文字。
- `request_id`:這一次請求的追蹤碼(回應標頭 `X-Request-Id` 也有)。**回報問題時請附上**。
- `details`(只有 `invalid_input` 有):`[{"path": "/text", "message": "..."}]`。

| HTTP | `error` | 意思 | 要重試嗎 |
|---|---|---|---|
| 401 | `missing_api_key` | 沒帶金鑰 | 否 |
| 401 | `invalid_api_key` | 金鑰錯誤或已撤銷 | 否 |
| 401 | `api_key_expired` | 金鑰已到期 | 否,換新金鑰 |
| 402 | `quota_exceeded` | 本期配額(含超量上限)用盡 | 否,等下一期或升級方案 |
| 403 | `subscription_inactive` | 訂閱不是生效狀態(例如逾期未付已暫停) | 否,處理帳單 |
| 403 | `feature_not_in_plan` | 方案不含這個功能 | 否 |
| 403 | `ip_not_allowed` | 來源 IP 不在白名單 | 否 |
| 404 | `feature_unknown` | 沒有這個功能代碼 | 否 |
| 404 | `job_not_found` | 工作不存在、已過期,或不是這把金鑰發起的 | 否 |
| 413 | `payload_too_large` | 請求內容超過 1 MB | 否 |
| 422 | `invalid_input` | 輸入不符合功能的格式,或不是合法 JSON(看 `details`) | 否,改輸入 |
| 429 | `rate_limited` | 太頻繁 | **是**,等 `Retry-After` |
| 500 | `server_error` | 平台錯誤 | 是,退避重試;持續發生請附 `request_id` 聯絡 |
| 503 | `upstream_unavailable` | 暫時無法確認訂閱資格 | **是**,等 `Retry-After` |

## 7. 重試建議

- 只重試 `429`、`500`、`503`,以及連線逾時。用指數退避(1s、2s、4s…,上限 30s)加隨機抖動。
- **`POST /v1/{feature}` 不是冪等的**:同步呼叫在逾時後重試,可能被執行並計量兩次。
  處理時間可能超過數秒的工作請用非同步功能(拿到 `job_id` 之後輪詢,輪詢本身可以安全重試)。
- `402` / `403` / `422` 重試不會有不同結果。

## 8. 支援

- 問題回報請附:`request_id`、呼叫時間(含時區)、功能代碼、金鑰前綴(`sk_live_xxxx`,**不要貼完整金鑰**)。
- 懷疑金鑰外洩:立刻在會員後台撤銷,並通知我們。
