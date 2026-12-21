# CRM 平台

通用型**訂閱平台 + CRM**:把任意外部 API 包成模組、轉成可訂閱功能賣給會員,並管理
會員、訂閱層級、用量與計費。平台刻意設計成「把任意外部 API 包成模組」,可換成任何外部服務。

> 規模目標:數十個訂閱戶 → 單機 + Docker Compose,不上 K8s。市場先台灣(綠界/藍新 + 電子發票)。

## 架構

Monorepo,三個 app + 一份共用契約:

| 元件 | 技術 | 角色 | 對外埠 |
|---|---|---|---|
| **front** | React + Vite + TS、Tailwind/HeroUI、TanStack、Sanctum | 管理員後台前端 | `5173` |
| **dbap** | Laravel + MySQL、Redis、Horizon、Sanctum、spatie/permission | 控制平面:金流·訂閱·權益·功能註冊。**唯一 DB 寫入權威** | `8000` |
| **api** | Laravel + Guzzle、Redis、Horizon | 資料平面 / 整合層:對外閘道、驗 key、計量、配額 | `8001` |

外部:各功能模組對應的外部 API 服務,api 用 HTTP 串接(本平台不含外部服務本身)。

```
瀏覽器 ─▶ front ─▶ dbap(/admin/*, Sanctum)─▶ MySQL/Redis
訂閱戶 ─ API key ─▶ api ─(Redis 快照 / X-Internal-Token)─▶ dbap(/internal/*)→ 外部 API 服務
```

## 快速開始

```bash
cp .env.example .env          # 填 MYSQL_*、INTERNAL_TOKEN、各外部模組服務網址
docker compose build
docker compose up -d
docker compose exec dbap php artisan key:generate
docker compose exec dbap php artisan migrate --seed
```

完整一鍵安裝步驟、埠衝突處理、正式環境注意 → **[`DEPLOYMENT.md`](DEPLOYMENT.md)**。

## 文件

| 檔案 | 內容 |
|---|---|
| [`DEPLOYMENT.md`](DEPLOYMENT.md) | 架構、邏輯、一鍵安裝、API 介面、進度 |
| [`CLAUDE.md`](CLAUDE.md) | 專案總綱、決策、鐵則、開發順序(AI 代理入口) |
| [`docs/REQUIREMENTS.md`](docs/REQUIREMENTS.md) | 功能與 MVP 範圍 |
| [`docs/CONTRACTS.md`](docs/CONTRACTS.md) | 資料表 + dbap↔api 介面契約 |
| [`apps/front/CLAUDE.md`](apps/front/CLAUDE.md) | 前端美學與慣例 |

## 鐵則(摘要)

1. 金流/訂閱/權益寫入**一律經 dbap**。
2. api **不直接讀寫業務 DB** —— 只用 Redis + HTTP 走 dbap `/internal/*`。
3. API key **只存雜湊**,明文只在建立時顯示一次。
4. `/internal/*` 用 `X-Internal-Token` 保護,不對外。
5. 失敗的功能呼叫預設不計費,但留 usage 紀錄。
6. 金額用 **DECIMAL** + 每筆帶 `currency`(多幣別)。
7. schema 變更只在 dbap 做 migration。

## 進度

dbap(控制平面 + 管理 API + billing)✅ · front(管理後台 SPA)✅ · **api(資料平面)⏳ 尚未 scaffold**。
詳見 `DEPLOYMENT.md` §7。
