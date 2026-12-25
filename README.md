# CRM 平台 — 模組化訂閱制平台 + 計量計費 CRM

通用型 **訂閱平台 + CRM**：把任意外部 API 包成可插拔模組、轉成可訂閱方案販售給會員，並完整管理會員、訂閱生命週期、混合計量計費、API 金鑰與稽核。

> 規模目標：單機 + Docker Compose（MySQL 8 + Redis + Horizon），市場優先台灣（支援多幣別、假金流沙盒仿綠界/藍新 HMAC 驗簽、假電子發票開立與作廢/折讓）。

## 架構

Monorepo，四個 app + 一份共用契約：

| 元件 | 技術 | 角色 | 開發埠 |
|---|---|---|---|
| **front** | React + Vite + TS、HeroUI、TanStack Query/Table、GSAP | 管理員後台 SPA（RBAC + 2FA） | `5173` |
| **front-member** | React + Vite + TS、HeroUI、GSAP | 會員自助前台（公開定價、註冊驗證、結帳、帳單、金鑰） | `5174` |
| **dbap** | Laravel 13 + MySQL、Redis、Horizon、spatie/permission | 控制平面：金流、訂閱、權益、計費、稽核。**唯一 DB 寫入權威** | `8000` |
| **api** | Laravel 13 + Guzzle、Redis、Horizon | 資料平面 / 對外閘道：驗 API key、singleflight 快取、計量、限流 | `8001` |

```
瀏覽器 ─▶ front / front-member ─(同源反代)─▶ dbap (/admin/*, /member/*) ─▶ MySQL / Redis
訂閱戶 ─ API key ─▶ api ─(Redis 快照 / X-Internal-Token)─▶ dbap (/internal/*) ─▶ 外部 API 服務
```

## 核心功能與進度

- **dbap（控制平面）**：✅ 客戶 CRM、方案與服務目錄、混合計費關帳（月費 + 超量區塊計價）、催繳狀態機（`past_due` → 寬限停權 → 補繳自動復權）、試用轉正、期末取消/恢復、期中升級補差額（Proration）、排程降級、仿綠界 HMAC-SHA256 假金流沙盒與冪等 Webhook、假電子發票開立/作廢/折讓、RBAC + TOTP 2FA、append-only 稽核與 DB 層 CHECK 不變量。
- **front（管理後台）**：✅ 儀表板、客戶詳情、服務模組與方案上架、訂閱管理與金流模擬器、帳單與退款折讓、API Key 輪換與白名單、異常偵測、發信紀錄、稽核日誌、子管理員權限。
- **front-member（會員自助）**：✅ 公開定價頁 `/pricing`、自助註冊與信箱 6 碼驗證、假收銀台結帳與換卡、首次開通自動發行 API Key、用量進度與預估超量費、B2B 統編 / B2C 載具設定、線上補繳帳單。
- **api（資料平面）**：✅ 公開 `POST /v1/{feature}`（含 `echo` / `echo_async` 示範模組）、Redis 權益快照 + singleflight 防風暴、原子配額預留、非同步批次用量回報與自動重建。

## 快速開始

```bash
cp .env.example .env          # 填 MYSQL_*、INTERNAL_TOKEN 等設定
docker compose build
docker compose up -d
docker compose exec dbap php artisan key:generate
docker compose exec dbap php artisan migrate --database=mysql_migrator --seed
# 選用：載入展示用服務方案、示範會員與唯讀管理員帳號
docker compose exec dbap php artisan db:seed --class=DemoCatalogSeeder
```

完整部署與維運說明 → **[`DEPLOYMENT.md`](DEPLOYMENT.md)**。

## 展示測試帳號（執行 `DemoCatalogSeeder` 後可用）

| 角色 | 入口 | 帳號 | 密碼 | 權限 / 用途 |
|---|---|---|---|---|
| 唯讀管理員（面試體驗） | 管理後台 `/login` | `viewer@showcase.test` | `Viewer1234!` | 僅 `*.view` 檢視權限，可完整瀏覽後台但無法修改資料 |
| 專業版會員（含超量用量） | 會員端 `/login` | `demo@showcase.test` | `Demo1234!` | 體驗升級補差額、預約降級、期末取消、換卡、發票設定 |
| 欠費補繳會員 | 會員端 `/login` | `overdue@showcase.test` | `Demo1234!` | 體驗 `past_due` 欠費線上補繳與自動復權 |

## 開發歷程與負責範圍

- **開發期間**：2026-06 ～ 2026-12（獨立全端設計與實作）
- **負責範圍**：
  - 系統架構設計（控制平面 `dbap` 與資料平面 `api` 分離、Redis 共享快照契約）
  - MySQL 8 資料庫設計與 DB 層安全不變量（`DECIMAL` 精確計費、`CHECK` 約束、`audit_logs` append-only trigger、最小權限 DB 帳號矩陣）
  - Laravel 後端控制平面、資料平面閘道、混合計費與催繳引擎、仿綠界/藍新策略模式金流沙盒
  - React + TypeScript 雙前端（管理後台與會員自助中心）與無障礙 / XSS 防護
  - CI/CD 安全關卡（Larastan L8、Pint、PHPUnit 真實 MySQL/Redis 測試、路由授權檢查、`gitleaks`、破壞性 migration 阻擋、k6 壓測）

## 文件

| 檔案 | 內容 |
|---|---|
| [`DEPLOYMENT.md`](DEPLOYMENT.md) | 架構、邏輯、安裝、API 介面、進度 |
| [`CLAUDE.md`](CLAUDE.md) | 專案總綱、決策、鐵則、開發規範 |
| [`docs/REQUIREMENTS.md`](docs/REQUIREMENTS.md) | 功能與 MVP 範圍 |
| [`docs/CONTRACTS.md`](docs/CONTRACTS.md) | 資料表 + dbap↔api 介面契約 |
| [`docs/API.md`](docs/API.md) / [`docs/openapi.yaml`](docs/openapi.yaml) | 對外公開 v1 API 文件 |
| [`tools/loadtest/README.md`](tools/loadtest/README.md) | k6 壓測腳本與實測數據 |

## License

本專案採用 [MIT License](LICENSE)。
