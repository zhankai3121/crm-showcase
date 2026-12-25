# CRM 平台 — 架構、邏輯與部署指南

> 給人類與 AI 代理的單一入口部署文件。讀完即可**一鍵安裝**並理解系統如何運作。
> 設計總綱見 `CLAUDE.md`;功能範圍見 `docs/REQUIREMENTS.md`;資料表與介面契約見 `docs/CONTRACTS.md`。
>
> ⚠️ **正式環境的部署 / 回滾 / 備份 / 事故程序在 `docs/RUNBOOK.md`**,本檔講的是架構與開發環境。

---

## 1. 系統是什麼

通用型**訂閱平台 + CRM**:把任意外部 API 包成模組、轉成可訂閱功能賣給會員,並管理
會員、訂閱層級、用量與計費。平台刻意設計成「把任意外部 API 包成模組」,可換成任何外部服務。

- 規模目標:數十個訂閱戶 → **單機 + Docker Compose**,不上 K8s、不上重型監控。
- 市場:先台灣 → 金流走本地閘道(綠界 ECPay / 藍新 NewebPay)+ 電子發票(尚未實作)。
- 計費:混合制(月費含額度 + 超量加收)。計量單位依模組(features.unit:字數 / 分鐘 / 次數 / 一次性)。

---

## 2. 架構(三個 app + 一份共用契約)

```
                    瀏覽器(管理員)
                          │  Sanctum cookie/token
                          ▼
   ┌──────────────┐   admin API    ┌──────────────────────────────┐
   │  front       │ ─────────────▶ │  dbap(控制平面 / Laravel)   │
   │  React+Vite  │  :8000/admin/* │  ★ 唯一 DB 寫入權威            │
   │  :5173       │ ◀───────────── │  金流·訂閱·權益·功能註冊       │
   └──────────────┘                │  MySQL + Redis + Horizon      │
                                   └───────▲──────────────┬────────┘
                                           │ /internal/*  │ 寫 DB
                          X-Internal-Token │ (查資格·用量)│
                                           │              ▼
   訂閱戶 ─ API key ─▶ ┌──────────────────┴───┐      ┌─────────┐
                       │  api(資料平面/Laravel)│      │ MySQL 8 │
                       │  :8001                │      │ Redis 7 │
                       │  驗 key·配額·計量·閘道 │      └─────────┘
                       └───────────┬───────────┘
                                   │ HTTP(Guzzle)
                                   ▼
                       外部 API 服務(每個模組一個,本平台不含外部服務本身)
```

| 元件 | 技術 | 角色 | 對外埠 |
|---|---|---|---|
| **front** | React + Vite + TS、Tailwind + HeroUI、TanStack Query/Table、RHF + Zod、Sanctum | 管理員後台前端 | `5173` |
| **dbap** | Laravel 11 (PHP 8.4) + Eloquent + MySQL、Redis、Horizon、Sanctum、spatie/permission | **控制平面核心**:金流、訂閱、權益、功能註冊、寫 DB、migrate/seed。唯一 DB 寫入權威 | `8000` |
| **api** | Laravel + Guzzle、Redis、Horizon;API key 驗證 + rate limit | **資料平面 / 整合層**:對外閘道、驗 key、計量、配額 | `8001` |
| mysql | MySQL 8.0 (utf8mb4) | 業務資料 | `3306` |
| redis | Redis 7 | 快取 / 佇列 / 資格快照 | `6379` |

---

## 3. 核心邏輯(資料流)

**管理員寫入路徑**
管理員 → front → `dbap /admin/*`(Sanctum)。任何金流/訂閱/會員權益寫入**一律經 dbap**。

**訂閱戶功能呼叫路徑**
訂閱戶(帶 API key)→ `api` → 查資格:先讀 **Redis 資格快照**,miss 才打
`dbap /internal/entitlements/by-key`(帶 `X-Internal-Token`)→
快功能同步呼叫外部服務 / 慢功能丟 queue → 用量在 Redis 計數 →
批次回報 `dbap /internal/usage/batch` 落地。

**鐵則(實作必守,違反即架構錯誤)**
1. 影響金流 / 訂閱 / 會員權益的寫入,**一律經 dbap**。
2. **api 不直接讀寫業務 DB** —— 只用 Redis + HTTP 走 dbap 的 `/internal/*`。
3. API key **只存雜湊**,明文只在建立時顯示一次。
4. 內部端點 `/internal/*` 用 `X-Internal-Token` 保護,**不對外**。
5. 失敗的功能呼叫**預設不計費**,但要留 usage 紀錄。
6. 金額一律用 **DECIMAL** + 每筆帶 `currency`(多幣別),避免浮點誤差。
7. schema 變更只在 **dbap** 做 migration;api / front 不得自建業務表。

**連線位址(最常踩的雷)**
- 容器之間互連 → **服務名稱**:`http://dbap:8000`、`redis:6379`、`mysql:3306`。
- 瀏覽器(front 的 fetch)→ **host 對外埠**:`http://localhost:8000`(dbap)、`:8001`(api)。

---

## 4. dbap API 介面(目前已實作)

**`/admin/*`**(Sanctum 認證;把關用**操作權限** `permission:<module>.<view|manage>`,owner 由
`Gate::before` 全通。系統設定 / 品牌 / 子管理員為 **owner only**,不可委派)
- 認證:`POST login`、`GET me`、`POST logout`、`PUT account/setup`(首次登入設定帳密)、
  `PUT account/password`(系統頁變更自己的密碼)
- 儀表板:`GET dashboard`(任何登入管理員)
- 會員(members.view/manage):`GET members`、`GET members/{id}`、`POST/PUT members`、`PATCH members/{id}/status`
- 方案 / 配額(plans.view/manage):`GET/POST/PUT/DELETE plans`、`PUT plans/{id}/quotas`、`DELETE plans/{id}/quotas/{feature}`
- 功能(features.view/manage):`GET features`、`PATCH features/{id}`、`POST features/sync`
- 訂閱(subscriptions.view/manage):`GET subscriptions`、`POST/PUT`、`suspend`/`resume`/`cancel`、`close-period`
- API key(apikeys.view/manage):`POST subscriptions/{id}/api-keys`、`DELETE api-keys/{id}`
- 帳單(invoices.view/manage):`GET invoices`、`issue`/`pay`/`void`
- 稽核(audit.view):`GET audit-logs`
- 子管理員(**owner**):`GET agents`、`GET agents/catalog`、`POST agents`、
  `PUT agents/{id}/permissions`、`PATCH agents/{id}/status`
- 系統(**owner**):`GET/PUT system/settings`、`POST system/webhook/test`、
  `PUT system/branding`、`POST/DELETE system/branding/logo`;
  `POST system/client-errors`(前端錯誤回報 → 轉 Discord,任何登入管理員)
- 品牌(**公開可讀**,登入前要用):`GET branding` → `{site_name, logo_url}`

**`/internal/*`**(`X-Internal-Token` 保護,只給 api 用)
- `GET entitlements/by-key` — api 查資格 fallback
- `POST usage/batch` — api 批次回報用量

### 4.1 系統頁(維運設定)

front 導覽列最下方「系統」頁 **僅 owner 可見/可進**(非 owner 隱藏導覽項並擋路由),頁內用
**tabs** 切換功能(不含日誌檢視):
- **品牌外觀**:站名(顯示在側欄 `站名·console`、登入頁、瀏覽器標題)+ 上傳 Logo(同時當 favicon)。
  存 `system_settings`(`site_name`、`logo_path`);Logo 存 public disk(`storage:link` → `/storage/branding/*`)。
- **報錯 Webhook**:單一共用 Discord webhook URL + front/api/dbap 三開關,存
  `system_settings`(key-value);另有「送測試訊息」按鈕。

另有獨立「**設定**」頁(導覽列在「系統」上方,**任何登入管理員**含子管理員皆可進),tabs 放個人設定,
目前為**變更密碼**(`PUT /admin/account/password`,需驗目前密碼);未來個人設定加在此。

**報錯到 Discord 的路徑**:
- `dbap` 伺服器錯誤(5xx / 未預期例外,跳過 4xx/驗證/認證)由例外處理器自動推送。
- `front` 瀏覽器錯誤 POST `/admin/system/client-errors` → dbap 依 front 開關轉送(並留底 `frontend.log`)。
- `api` scaffold 後比照自報。
- 訊息含來源·等級·系統時間;推送邏輯在 `app/Services/DiscordReporter.php`。

### 4.2 權限模型與稽核(子管理員)

- **位置 / 可見性**:「子管理員」是**頂層導覽項**(在「客戶」與「訂閱」之間),不在系統頁;
  **僅最高管理員 owner 可見可操作**(nav 隱藏 + 路由擋 + 後端 `role:owner`)。清單**排除 owner 自己**。
- **權限目錄**:單一事實來源在 `config/permissions.php`(模組 × `view`/`manage`)。新增功能 → 加一行 →
  `php artisan permissions:sync`(seeder 也會跑)→ 權限自動建好並全給 owner。用 **spatie/laravel-permission**
  的既有表,不另建表。
- **指派**:owner = 超管(`Gate::before` 全通,不必逐項勾)。子管理員無角色、只持有逐項權限;
  可一鍵套範本(`config/permissions.php` 的 `templates`)。
- **把關**:路由用 `permission:<module>.<view|manage>`;`owner only` 的系統/品牌/子管理員管理用
  `role:owner`(刻意不可委派)。前端 `useAuth().can(perm)` 收 nav 與按鈕。
- **稽核全覆蓋**:`AuditMutations` 中介層自動記錄所有成功的寫入請求(遮蔽密碼);controller 有手動
  `AuditLogger`(帶 domain meta)時則由它記、中介層跳過,避免重複。
- **安全規則**:不可停用自己、不可停用 owner、子管理員不硬刪(改 `status=disabled` + 撤 token)。

### 4.3 api 資料平面(CONTRACTS §2)

對外公開 API,訂閱戶帶 API key 呼叫。**不碰業務 DB**——只用 Redis(shared 連線)+ HTTP 走 dbap `/internal/*`。

- **對外**:`POST /v1/{feature}`(Bearer / `X-Api-Key`)、`GET /v1/jobs/{id}`(查非同步結果)。
- **流程**(`AuthenticateApiKey` + `FeatureController`):API key → `sha256` → 讀 `ent:{key_hash}` 快照
  (miss 則 fallback dbap,dbap 順手回寫)→ 功能在方案內?→ IP 白名單 → rate limit(`rl:*`)→
  配額(`use:*` 計數,超量且無 overage → 402)→ 快功能同步回 200 / 慢功能入 queue 回 202 →
  成功才計量 + 排入用量回報。
- **回應碼**(§4):401 無效 key、403 不在方案/IP、402 配額用盡、429 超速(帶 `Retry-After`)、
  200 同步結果、202 `{job_id}`。
- **用量回報**:`UsageReporter` push 進 Redis 佇列,`usage:flush`(排程每分鐘)批次 POST
  `/internal/usage/batch`(冪等)→ dbap 寫 `usage_records`。
- **模組**:`app/Modules/`(`FeatureModule` 介面 + `ModuleRegistry`)。新增整合 = 實作介面 + 註冊 →
  `GET /internal/features/manifest` 自動帶出 → dbap `php artisan features:sync` upsert。
  目前內建 **demo 模組** `echo`(sync)、`echo_async`(async)證明全流程;接真實外部 API 照此介面實作。

---

## 5. 一鍵安裝

### 5.0 前置需求
- Docker + Docker Compose(WSL2 上開發;程式碼放 Linux 檔系統,別放 `/mnt/c`)。
- 本機**不需** PHP / Node;scaffold 與相依都在容器內裝。
- 外部 API 服務是各功能模組各自的外部依賴,沒接也能跑起平台(功能呼叫才會失敗)。

### 5.1 設定環境檔

**最快(推薦)**:一鍵生成 4 份 `.env`,自動填入跨檔一致的隨機密鑰(`MYSQL_PASSWORD`、`INTERNAL_TOKEN`)。
密鑰只留本機、不進 git。
```bash
bash bin/setup-env.sh          # 生成 根/dbap/api/front 的 .env(--force 可覆寫,會先備份)
```

> **密鑰一致性**:`MYSQL_PASSWORD`(根 == dbap `DB_PASSWORD`)與 `INTERNAL_TOKEN`(根 == dbap == api)
> 必須跨檔相同,否則 DB 認證失敗或 api↔dbap 401。腳本已對齊;另外 `docker-compose.yml` 也以**根 `.env`
> 為準**把這兩個值注入 dbap/api 容器(覆寫 per-app `.env`),所以就算手動編輯沒對齊,跑起來仍一致。

**手動**:`cp .env.example .env`(根 + 三個 app),自己填值。每個 Laravel app 的 `.env` 重點:
```
# dbap / api 共用
DB_CONNECTION=mysql  DB_HOST=mysql  DB_PORT=3306  DB_DATABASE=crm
DB_USERNAME=crm      DB_PASSWORD=<同 MYSQL_PASSWORD>
REDIS_HOST=redis     QUEUE_CONNECTION=redis  CACHE_STORE=redis
# api 額外(完全不碰業務 DB)
SESSION_DRIVER=redis  DBAP_INTERNAL_URL=http://dbap:8000
INTERNAL_TOKEN=<同根 .env>  EXTERNAL_<MODULE>_BASE_URL=<各外部模組服務網址>
# front(Vite;用瀏覽器對外埠)
VITE_DBAP_URL=http://localhost:8000   VITE_API_URL=http://localhost:8001
```

### 5.2 長出 app(只有第一次才需要;三個 app 都已 scaffold 在 repo 內)
> **目前狀態:`apps/dbap`、`apps/api`、`apps/front` 都已 scaffold 並 commit。**
> `apps/api` 是 **Laravel 13 + Horizon**,資料平面邏輯已實作(見 §4.3;目前接 demo `echo` 模組)。
> clone 後不必再 create-project,只要設定 `.env`(§5.1)+ `composer install` / `npm install` 即可。
> 下面指令只在從零重建時才用:
```bash
docker run --rm -v "$PWD":/app -w /app composer:2 create-project laravel/laravel apps/dbap   # 已存在,略過
docker run --rm -v "$PWD":/app -w /app composer:2 create-project laravel/laravel apps/api     # 已存在,略過
npm create vite@latest apps/front -- --template react-ts                                        # 已存在,略過
```

### 5.3 裝相依
套件已寫進各 `composer.json` 且 **`composer.lock` 有 commit** → `composer install` 照鎖檔裝**完全相同版本**,
跨機器一致(別用 `composer update`)。若 install 失敗,通常是 GitHub/packagist 連線問題,非版本問題。
```bash
docker compose build
for s in dbap api; do docker compose run --rm $s composer install; done
docker compose run --rm front npm install
```

### 5.4 啟動 + 初始化
```bash
docker compose up -d
docker compose exec dbap php artisan key:generate && docker compose exec dbap php artisan horizon:install
docker compose exec api  php artisan key:generate && docker compose exec api  php artisan horizon:install
docker compose exec dbap php artisan migrate --seed
docker compose exec dbap php artisan storage:link        # 品牌 Logo 上傳走 public disk,需要 /storage 連結
docker compose exec dbap php artisan permissions:sync    # 同步權限目錄(--seed 已含;既有 DB 升級時單獨跑)
```
> **seeder 目前只種平台外殼**:RBAC 角色 + 1 個初始 owner 帳號(首次登入強制設定自己的帳密)+ 系統設定預設值。
> 不種功能、方案、訂閱、金鑰等示範資料 —— 登入後各表為空,接通外部 API 模組後再補。

### 5.5 驗證
- front:`http://localhost:5173`
- dbap:`http://localhost:8000`(admin API)
- api:`http://localhost:8001`
- **首次登入**:以 seeder 建立的初始管理員帳密登入(見 `DatabaseSeeder.php`)→ 強制進入「設定帳號密碼」頁,設定自己的帳號、
  顯示名稱(留空用帳號,header 即顯示此名)與密碼(舊 token 全撤銷、重發);之後一律用新帳密登入。
  流程:登入帶 `must_change_credentials` → front 鎖在 `/setup` → `PUT /admin/account/setup` 設定後放行。
- **實測 api `echo` 端到端**(選用):一鍵種 demo 方案/訂閱/金鑰並印出明文 key,然後直接打:
  ```bash
  docker compose exec dbap php artisan features:sync                 # 從 api 帶入 echo 模組(api 要先起來)
  docker compose exec dbap php artisan db:seed --class=DemoSeeder    # 建 demo 資料 + 印 DEMO API KEY
  curl -X POST http://localhost:8001/v1/echo -H "Authorization: Bearer <key>" \
       -H 'Content-Type: application/json' -d '{"text":"hello"}'      # → {"result":"hello"}
  ```

---

## 6. 服務埠與本機埠衝突

預設對外埠:front `5173`、dbap `8000`、api `8001`、mysql `3306`、redis `6379`。

若這些 host 埠被其他專案佔用,本機放一份 **`docker-compose.override.yml`**(已 gitignore,
每台機器自理)改對外埠;容器之間仍用服務名稱互連,不受影響。範例(本機目前用此偏移):
```yaml
services:
  mysql: { ports: !reset [] }            # 不對 host 公開
  redis: { ports: !reset [] }
  dbap:  { ports: !override ["18000:8000"] }   # 瀏覽器走 http://localhost:18000
  api:   { ports: !override ["18001:8001"] }
  front: { ports: !override ["15173:5173"] }
```
> 用 override 時,`apps/front/.env` 的 `VITE_DBAP_URL`/`VITE_API_URL` 也要改成對應的對外埠。

---

## 7. 開發進度與後續

| 步驟 | 內容 | 狀態 |
|---|---|---|
| 0 | 契約 + schema 定案(`docs/CONTRACTS.md`) | ✅ |
| 1 | dbap:控制平面 scaffold + 內部契約 | ✅ |
| 2 | dbap:管理 API + Sanctum auth / billing 引擎 | ✅ |
| 3 | front:管理後台 SPA(MVP 六塊 + 儀表板 + audit) | ✅ |
| 3.1 | 系統頁:Discord 報錯 webhook 設定(front/api/dbap 三開關)+ 錯誤自動推送 Discord | ✅ |
| — | api:Laravel 13 + Horizon 骨架 | ✅ |
| — | api:資料平面邏輯(API key 驗證 + 資格快照/fallback + 計數 + rate limit + 配額 + 用量回報 + 模組) | ✅ |
| — | api:接第一個**真實**外部 API 模組(目前是 demo `echo` 模組) | ⏳ |
| 4 | 整合跑通:發 key → 打 api → 配額 → 用量回流 → 出帳單 | ⏳ |
| 5 | 金流串接(綠界/藍新 + 發票)、訂閱戶自助前端、通知、異常偵測 | ⏳ |
| — | 先擱置:重型監控、K8s | ⏸ |

---

## 8. 正式環境注意

- 現有 PHP 映像(`docker/php.Dockerfile`)是 **dev 版**:`php artisan serve` + volume 掛載原始碼。
  正式環境另做 **php-fpm + nginx**(或 Laravel Octane/Swoole)+ opcache。
- Horizon worker 用 Docker 的 `restart: unless-stopped` 取代 Supervisor。
- 密鑰(`APP_KEY`、`INTERNAL_TOKEN`、DB 密碼、金流憑證)走環境變數,**不入 git**(見 `.gitignore`)。
