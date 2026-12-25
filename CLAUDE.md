# CRM 平台 — 專案總綱(Claude Code 入口)

> 這是給 AI 編碼代理(Claude Code）的專案總綱。**開工前先讀完本檔**,再讀
> `docs/REQUIREMENTS.md`(要做什麼)、`docs/CONTRACTS.md`(資料表 + 介面契約)、
> `apps/front/CLAUDE.md`(前端美學與慣例)。所有實作都要遵守本檔的「鐵則」。
>
> **編碼紀律與記憶系統**:本專案內建 `agent-foundations` skill
> (`.claude/skills/agent-foundations/`,來源 github.com/zhankai3121/zhan-skills)。
> A 部分管「怎麼改碼」(先想再寫、精簡優先、外科式改動、目標驅動);
> B 部分管「agent 怎麼記」(三層記憶架構)。開非瑣碎任務或動 memory/config 檔前,
> 自動觸發或用 `/agent-foundations` 載入。

---

## 1. 這是什麼

一個 **通用型訂閱平台 + CRM**:把任意外部 API 整合成模組、轉成可訂閱的功能賣給會員,
並管理會員、訂閱層級、用量與計費。平台刻意設計成「**把任意外部 API 包成模組,換成任何外部服務都行**」;
第一個整合模組接通後再補功能特定細節。

## 2. 三個元件與分工

Monorepo,三個 app + 一份共用契約:

| 元件 | 技術 | 角色 | 負責人 |
|---|---|---|---|
| **front** | React | 管理員後台前端 | A(前端+後端) |
| **dbap** | Laravel | **控制平面核心**:金流、訂閱、會員權益、功能註冊、寫 DB、migrate/seed。唯一 DB 寫入權威 | A |
| **api** | Laravel | **資料平面 / 整合層**:對外閘道,整合外部 API、驗 API key、計量、配額 | B(模組+後端) |

外部:各功能模組對應的**外部 API 服務**,api 用 HTTP 串接(**本平台不含外部服務本身**)。

**資料流**
- 管理員 → front → dbap(寫金流/訂閱/權益**必經 dbap**)
- 訂閱戶 → api(帶 API key)→ api 查資格(讀 Redis 快照,miss 才問 dbap)→
  快功能同步呼叫外部 / 慢功能丟 queue → 用量回報 dbap

## 3. 已定案的決策(不要更動)

- 功能呼叫走 **api**,api 去 **dbap** 查訂閱資格(以 Redis 快照優化,見 CONTRACTS §2.1)。
- 現階段 **monorepo**;將來有多人開發需求再拆多 repo。
- 規模:先以**數十個訂閱戶**設計 → 單機 + Docker Compose,**不上 K8s**、不上重型監控。
- 計費:**混合制**(月費含額度 + 超量加收)。計量單位依模組(`features.unit`:**字數 / 分鐘 / 次數 / 一次性**)。
- 市場:**先台灣** → 金流用本地閘道(綠界 ECPay / 藍新 NewebPay)+ **電子發票**。
  ⚠️ Laravel Cashier 只支援 Stripe/Paddle,**台灣閘道要另接**(社群套件或自接)。
- 資料庫:**MySQL 8**(utf8mb4)。
- 功能優先序:依實際接通的外部 API 模組決定(平台不綁特定功能)。

## 4. 技術棧

- **front**:React + Vite + TypeScript、Tailwind + HeroUI、React Router(SPA 模式)、
  **TanStack Query**(server state)、**TanStack Table**(資料表)、**React Hook Form + Zod**(表單)、
  **session cookie + CSRF**(認證)、**GSAP**(動態)。詳見 `apps/front/CLAUDE.md`。
- **dbap**:Laravel + Eloquent + **MySQL**、Redis、Queue + **Horizon**、session guard(`web` = Agent、`member` = Member)、
  **spatie/laravel-permission**(RBAC)。
- **api**:Laravel + **Guzzle**、Redis、Queue + **Horizon**;對外 **API key 驗證 + rate limit**;
  之後需串流/高併發時可上 **Laravel Octane**(Swoole/RoadRunner)。

## 5. Monorepo 結構

```
crm/
├─ CLAUDE.md              # 本檔(專案總綱)
├─ docs/
│  ├─ REQUIREMENTS.md     # 功能與 MVP 範圍
│  └─ CONTRACTS.md        # 資料表 + dbap↔api 契約(MySQL)
├─ apps/
│  ├─ front/              # React;另有 apps/front/CLAUDE.md(前端美學/慣例)
│  │  └─ src/styles/tokens.css   # design tokens 起手
│  ├─ dbap/               # Laravel 控制平面
│  └─ api/                # Laravel 資料平面
├─ docker/
│  └─ php.Dockerfile      # dbap / api 共用 PHP 映像
├─ docker-compose.yml
└─ .env.example
```

## 6. 開發環境與鐵則

- 在 **WSL2** 開發;程式碼放 Linux 檔案系統(`~/` 底下,**別放 `/mnt/c`**);用 **VS Code + WSL 擴充**。
- 全部用 docker-compose 跑(見 §8)。
- **連線位址(最常踩的雷)**:容器之間互連用**服務名稱**(`http://dbap:8000`、`redis`、`mysql`);
  瀏覽器一律走**同網域相對路徑**(`/admin`、`/member`、`/storage`),由 Vite proxy / nginx 轉給 dbap
  (cookie 認證需同源;dbap / api 不上外網)。

**鐵則(實作必守)**
1. 影響金流 / 訂閱 / 會員權益的寫入,**一律經 dbap**。
2. **api 不直接讀寫業務 DB**——只用 Redis + 透過 HTTP 走 dbap 的 `/internal/*`。
3. API key **只存雜湊**,明文只在建立時顯示一次。
4. 內部端點 `/internal/*` 用 `X-Internal-Token` 保護,**不對外**。
5. 失敗的功能呼叫**預設不計費**,但要留 usage 紀錄。
6. 金額一律用 **DECIMAL**(非 float)避免浮點誤差;**支援多幣別**,每筆帶 `currency`(見 CONTRACTS §0)。
7. 凡是 schema 變更只在 **dbap** 做 migration;api / front 不得自建業務表。

## 7. 路線圖

MVP 已完成(現況見 §9);詳見專案文件。

## 8. 如何跑起來(bootstrap)

```bash
# 0) 長出三個 app(用 composer / node 映像,本機不必裝 PHP）
docker run --rm -v "$PWD":/app -w /app composer:2 create-project laravel/laravel apps/dbap
docker run --rm -v "$PWD":/app -w /app composer:2 create-project laravel/laravel apps/api
npm create vite@latest apps/front -- --template react-ts

# 1) 設定:cp .env.example .env 並填值;再依 .env.example 末尾,把
#    apps/dbap/.env、apps/api/.env、apps/front/.env 的 host/連線設定改好
#    (DB_CONNECTION=mysql、DB_HOST=mysql、REDIS_HOST=redis…)

# 2) 裝相依 + 套件
docker compose build
for s in dbap api; do
  docker compose run --rm $s composer install
  docker compose run --rm $s composer require laravel/horizon
done
docker compose run --rm dbap composer require spatie/laravel-permission

# 3) 起來 + 初始化
docker compose up -d
docker compose exec dbap php artisan key:generate && docker compose exec dbap php artisan horizon:install
docker compose exec api  php artisan key:generate && docker compose exec api  php artisan horizon:install
docker compose exec dbap php artisan migrate --seed
```

服務埠:front `:5173`、dbap `:8000`、api `:8001`、mysql `:3306`、redis `:6379`。
> 本機開發因埠衝突走 `docker-compose.override.yml`:dbap `:18000`、api `:18001`、front `:15173`、front-member `:15174`;mysql/redis 不對 host 公開(容器內仍 `mysql:3306`/`redis:6379`)。

---

## 9. 現況與必守規則

MVP 平台外殼 + 資料平面已上線。細節各有 SSoT:計費 / 訂閱 `docs/CONTRACTS.md` §6、部署 `DEPLOYMENT.md`、
事故與維運 `docs/RUNBOOK.md`、對外 API `docs/API.md` / `docs/openapi.yaml`。
逐項實作史不寫在這裡——看 `git log -p -- CLAUDE.md`。

**元件**
- front(admin):客戶、方案、訂閱、API key、功能、帳單、稽核、發信紀錄、異常事件、設定、系統、子管理員。
- front-member:會員自助 — 總覽、帳單、API 金鑰。
- api:公開 `POST /v1/{feature}`,`echo` 為示範模組。各服務埠見 §8。
- 排程:dbap-scheduler / api-scheduler 容器跑 `schedule:work`;**api-scheduler 沒起,用量不會進 dbap**(`usage:flush`)。
- 對外只經 Cloudflare Tunnel 公開兩個前端,**dbap / api 不上外網**。部署設定大半在 gitignore 的檔案
  (`.env`、`docker-compose.override.yml`),git diff 看不到——**部署設定均位於 gitignore 檔內**。

**前端**
- 認證:session cookie + CSRF,兩個 guard(`web` = Agent、`member` = Member);憑證不進 `localStorage`;
  API 一律走同網域相對路徑(`/admin`、`/member`、`/storage`)。
- 字體用 `@fontsource-variable/*` 自架(正式環境 CSP 是 `default-src 'self'`)。
- 提示走 `lib/toast.ts`;不可逆操作用 `components/ui/ConfirmDialog.tsx`(要求輸入關鍵字)。

**後端**
- 錯誤信封:dbap 回 `{error:{code,message,request_id,details}, message}`;api(v1)的 `error` 是字串代碼
  (CONTRACTS §4 已凍結,代碼字典 `app/Support/V1Error.php`)。5xx 在非 debug 下只回通用句子。
- 限流集中在 `RateLimitServiceProvider`;`RateLimitHeaders` 中介層必須掛最外層(才讀得到 ThrottleRequests
  最後寫的值);分頁一律 `Pagination::perPage()`(上限 100)。
- 會員自助端點一律 scope 到 `$request->user()`,輸出走 `app/Http/Resources/Member/*` 白名單;
  管理端仍直接回 Model(機密欄位靠 `$hidden`)。
- 金額用 `Brick\Math\BigDecimal`;超量公式只在 `App\Support\OverageCalculator`。
- 圖片上傳一律經 `App\Support\ImageUpload`(magic bytes → GD 重畫;不收 SVG)。
- 後台 2FA 兩段式:密碼過了只在 session 放 5 分鐘待驗票(尚未登入),`POST /admin/login/2fa` 才真正登入;
  `AUTH_REQUIRE_2FA_ROLES`(預設 owner)強制啟用。
- Horizon `timeout`(60)必須小於 queue `retry_after`(90)。

**資料庫**
- 執行期帳號 `crm` 無 DDL;部署跑 migration 用 `php artisan migrate --database=mysql_migrator`。
  **新增表要重跑 `bin/db-grants.sh`**(權限逐表發)。
- 不變量在 DB 層(CHECK + `audit_logs` append-only trigger);`db:invariants` 每日掃。

**CI 關卡**(任一紅即擋):Larastan L8(baseline 外的新錯誤)、Pint、測試、`composer audit`、
npm lint/build/audit、gitleaks、破壞性 migration(`bin/check-migrations.sh`,破例用 `BREAK-GLASS` 註記)、
映像 trivy + SBOM、`xss`(未標 `xss-ok:` 的 sink 即擋)、`a11y`(axe critical/serious)、
`php artisan route:authz-check`(admin/member 端點要有 guard 與 permission/role;例外寫進命令內 ALLOWED 並附理由)、
`bin/audit-sql-injection.sh`(未標註的原生 SQL 拼接);dbap job 另實跑 migration + `db:invariants`。
改 workflow:第三方 action 一律釘 40 字元 SHA、頂層 `permissions: contents: read`;
改映像:基底映像釘 digest、`.dockerignore` 用白名單寫法。

**測試**
- 跑真實 MySQL + Redis——一半防線在 DB(CHECK、trigger、DECIMAL、嚴格 sql_mode),別換 sqlite。
  資料庫 `crm_test`(需先建並授權給 `crm_migrator`),連線 `mysql_migrator`:`docker compose exec dbap php artisan test`。
- 陷阱:PHPUnit `<env force="true">` 只寫 `$_ENV`,Laravel 讀 `$_SERVER` 優先——`tests/bootstrap.php` 負責同步,
  拿掉它測試會安靜地打到開發資料庫。
- 陷阱:`sessions.user_id` 用預設 guard 寫(member 的 session 那欄是 NULL);撤銷 session 要比對
  payload 裡的 `login_<guard>_<hash>`。
- E2E:`tools/e2e/smoke.mjs`(Playwright,需真實帳密與 `ADMIN_TOTP_SECRET`,不進 PR CI)。

**刻意設計(別當 bug 修)**
- `crm_signed_in_{guard}` cookie 非 HttpOnly、只放 `'1'`:沒有憑證意義,只讓 SPA 冷啟動時跳過註定 401 的 `/me`。
- Discord webhook URL 有主機白名單(`app/Rules/DiscordWebhookUrl`):拿掉就是一支能以伺服器身分打內網的端點。
- 登入失敗(帳號不存在 / 密碼錯 / 已停用)回同一句話,帳號不存在時照跑一次 bcrypt(`LoginGuard`,防枚舉)。
- DB 連線 `DB_SSL_VERIFY=false`:自簽憑證 CN 對不上主機名;擋被動竊聽、不擋中間人,換自有 CA 後再打開。

**尚未做**:#10 金流(綠界 / 藍新)+ 電子發票、異常 `geo`(GeoIP)。

---

**給代理的提醒**:任何牽涉跨元件的改動,先確認是否符合 §6 鐵則與 `docs/CONTRACTS.md` 的契約;
不確定就停下來、在該檔補上設計,再實作。
