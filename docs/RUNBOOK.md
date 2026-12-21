# 部署 Runbook

> 半夜三點要照著做的東西,寫給當下的自己。每一步都寫「怎麼驗證」——
> 沒有驗證步驟的程序在事故當下等於沒有。
>
> 架構與元件說明見 `DEPLOYMENT.md`。

---

## 0. 這套部署的形狀

單機 + Docker Compose,對外只公開兩個前端(Cloudflare Tunnel),dbap / api 不上外網。

| 檔案 | 用途 |
|---|---|
| `docker-compose.yml` + `docker-compose.override.yml` | 開發:掛原始碼、vite dev server |
| `docker-compose.prod.yml` | 正式:跑建置好的映像、nginx 靜態檔、執行期硬化 |
| `docker/php.prod.Dockerfile` | dbap / api 的正式映像(target `app` = php-fpm,`web` = nginx) |
| `docker/front.prod.Dockerfile` | 兩個前端的正式映像(node build → nginx) |
| `bin/build-images.sh` | 建置 + trivy 掃描 + SBOM + 映像夾帶機密檢查 |
| `bin/check-migrations.sh` | 破壞性 migration 硬阻擋 |
| `bin/backup-db.sh` / `bin/restore-drill.sh` | 備份 / 還原演練 |

正式環境的機密放 `.env.prod`(dbap)與 `.env.prod.api`(api),**兩個檔都在 gitignore**,
由 compose 於執行期注入容器,不烘進映像。

---

## 1. 例行部署(有 migration 的情況)

順序不可調換:**先 migrate,再上新程式**。新程式需要新 schema;而 migration 跑完、
新程式還沒上之前,**舊程式正在新 schema 上運行**——這就是 migration 必須向後相容的原因。

```bash
# 0) 取得要部署的版本,決定不可變 tag
git fetch origin && git checkout <sha>
export IMAGE_TAG=$(git rev-parse --short=12 HEAD)

# 1) 建置 + 掃描 + SBOM(任一失敗就停,不要 --skip)
bash bin/build-images.sh

# 2) 備份(migration 之前,一定要)
BACKUP_DIR=/srv/crm-backups bash bin/backup-db.sh

# 3) migration —— 獨立一步,只跑一次,不放 entrypoint
docker compose -f docker-compose.prod.yml run --rm dbap-app php artisan migrate --force --database=mysql_migrator
#    驗證:php artisan migrate:status 全部 Ran

# 4) 換版
docker compose -f docker-compose.prod.yml up -d

# 5) 驗證(煙霧測試,見 §3)
bash bin/smoke-test.sh
```

**為什麼 migration 不放 entrypoint**:擴到 N 個容器就有 N 個並發 migration,
失敗的容器還會 crash loop。

---

## 2. 回滾

程式可以回滾,schema 不行。所以回滾只有兩條路:

### 2.1 程式回滾(schema 沒變,或 schema 變更向後相容)

```bash
export IMAGE_TAG=<上一個已知良好的 sha>
docker compose -f docker-compose.prod.yml up -d
bash bin/smoke-test.sh
```
映像是用 tag 保存的,上一版還在本機 registry 裡(`docker images | grep crm-`),
不需要重建。**部署一律用不可變 tag**,`latest` 會讓「回到上一版」變成猜謎。

### 2.2 前滾(forward-fix,schema 已不可逆變更)

不可逆 migration 之後**沒有回滾**,只能往前修:寫一個新的補救 migration + 新版程式,
走完整流程重新部署。這是為什麼 `bin/check-migrations.sh` 要硬擋破壞性變更——
擋下來的每一次,都是省下一次半夜前滾。

### 2.3 演練

回滾程序**沒演練過就不算存在**。每季照 §2.1 在正式環境刻意回滾一次再滾回來,
記錄實測時間。

---

## 3. 煙霧測試(部署後必跑)

`bin/smoke-test.sh` 檢查:

| 檢查 | 通過標準 |
|---|---|
| dbap `/health` | 200 `{"status":"ok"}`(db / cache / queue 都通) |
| api `/health` | 200 |
| 兩個前端首頁 | 200 且回得到 `index.html` |
| 前端 → dbap 轉發 | `/admin/...` 回 401(不是 502:502 代表轉發壞了) |
| 安全標頭 | `X-Content-Type-Options` 在;無 `X-Powered-By` |
| `.env` 不可達 | 403/404 |

失敗就照 §2 回滾,不要「先觀察看看」。

---

## 4. 備份與還原

**排程**:照 `deploy/crontab.example` 裝進 `/etc/cron.d/crm` —— 每小時備份(保留 48 份,RPO 1 小時)、
每日 03:00 備份(保留 30 份)並 `rclone` 推異地、每週日 04:30 自動還原演練。每個工作成功 / 失敗都打心跳,
**監控端超時沒收到就告警**(備份靜默停掉只有這樣才會被發現)。
驗證上次備份時間:`ls -lt /srv/crm-backups/hourly | head -3`(最新一份應在 1 小時內)。

排程器本身也有心跳:dbap 設 `SCHEDULER_HEARTBEAT_URL`,每 5 分鐘打一次;關帳 / 催繳 / 異常掃描失敗、
queue job 失敗都會推 Discord 報錯頻道。

```bash
# 手動跑(與 cron 相同)。備份一定要加密:它是整個資料庫的可攜副本,
# 外洩等於資料庫外洩,而且前面沒有任何存取控制。金鑰不要跟備份放同一台機器(DB-35)。
BACKUP_DIR=/srv/crm-backups BACKUP_PASSPHRASE="$(cat /etc/crm/backup.pass)" \
  MYSQL_BACKUP_PASSWORD="$(cat /etc/crm/backup-db.pass)" bash bin/backup-db.sh

# 每季:還原演練(CD-65)。加密備份的演練同時也在驗證「金鑰還在、而且解得開」。
BACKUP_PASSPHRASE=... bash bin/restore-drill.sh /srv/crm-backups/crm-<stamp>.sql.gz.enc
```

**沒有驗證過還原的備份不算備份。** 一個從未被還原過的備份,和一個壞掉的備份,
在資料上看起來完全一樣。演練除了比對關鍵表列數,也會確認 append-only trigger 與
CHECK 約束跟著回來了——只還原資料、丟掉約束的備份,等於還原出一個沒有防線的資料庫。

### 演練紀錄

| 日期 | 備份檔 | 實測 RTO | 結果 | 備註 |
|---|---|---|---|---|
| (待填) | | | | |
| 2026-09-03 | dev 環境 `crm-20260903T112833Z.sql.gz.enc` | 14s | ✓ | 對稱加密備份;trigger 2/2、CHECK 6/6 都回來了 |

---

## 4.5 資料庫帳號與不變量(06-資料庫)

三個帳號,三種爆炸半徑(見 `bin/db-grants.sh`):

| 帳號 | 用途 | 有什麼 | 絕不可有 |
|---|---|---|---|
| `crm` | 應用執行期 | 業務表 CRUD;`audit_logs` 只能 SELECT/INSERT | DDL、改稽核 |
| `crm_migrator` | migration | DDL | 出現在執行期容器的 env |
| `crm_backup` | 備份 | SELECT / LOCK TABLES / SHOW VIEW / TRIGGER | 任何寫入 |

```bash
# 套用 / 重新對齊權限矩陣(**新增資料表後要重跑**:新表預設只有 SELECT/INSERT)
MYSQL_MIGRATION_PASSWORD=... MYSQL_BACKUP_PASSWORD=... \
  COMPOSE_FILE=docker-compose.prod.yml bash bin/db-grants.sh

# 驗證(要「實際試到失敗」才算數,不是看 SHOW GRANTS)
docker compose -f docker-compose.prod.yml exec -T mysql \
  sh -c 'mysql -ucrm -p"$MYSQL_PASSWORD" crm -e "CREATE TABLE zz(id int)"'      # 應失敗
docker compose -f docker-compose.prod.yml exec -T mysql \
  sh -c 'mysql -ucrm -p"$MYSQL_PASSWORD" crm -e "UPDATE audit_logs SET action=1"'  # 應失敗

# 不變量掃描(排程每日 02:00 跑一次,也可手動)
docker compose -f docker-compose.prod.yml run --rm dbap-app php artisan db:invariants

# DB 連線 TLS:新建的庫由 init script 準備好 CA;既有部署跑這支
COMPOSE_FILE=docker-compose.prod.yml bash bin/db-tls-setup.sh
```

### 測試資料庫(本機)

測試跑真實 MySQL,需要一個獨立的 `crm_test`(**不要**指向開發庫):

```bash
docker compose exec -T mysql sh -c 'mysql -uroot -p"$MYSQL_ROOT_PASSWORD" -e \
  "CREATE DATABASE IF NOT EXISTS crm_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
   GRANT ALL ON crm_test.* TO \"crm_migrator\"@\"%\"; FLUSH PRIVILEGES;"'

docker compose exec dbap php artisan test
docker compose exec api  php artisan test
```

---

## 5. 事故處理

### 5.1 網站 502 / 打不開

1. `docker compose -f docker-compose.prod.yml ps` —— 哪個容器不是 `healthy`?
2. `curl -s localhost:<port>/health` —— 回 `{"status":"fail","check":"db"}` 就是 DB 那一段。
3. `docker compose -f docker-compose.prod.yml logs --tail=100 <service>`
4. 前端 502 但 dbap `/health` 正常 → 檢查反代或 Cloudflare Tunnel 設定。
5. 五分鐘內沒有明確原因 → 直接回滾(§2.1),原因之後再查。

### 5.2 佇列塞住 / 帳單沒開

- `docker compose -f docker-compose.prod.yml logs dbap-horizon --tail=100`
- 排程沒跑?確認 `dbap-scheduler` 在跑(`schedule:work`)——**開發用 compose 沒有這個服務**,
  正式環境少了它,關帳 / 催繳 / 異常掃描全部不會發生。
- 手動補:`docker compose -f docker-compose.prod.yml run --rm dbap-app php artisan billing:close-due`

### 5.2.1 用量沒進 dbap(會員看到的本期用量不動 / 超量費是 0)

- `api-scheduler` 在跑嗎?它每分鐘跑 `usage:flush`,少了它用量永遠卡在 api 的 Redis。
- 卡了多少:`docker compose -f docker-compose.prod.yml exec redis redis-cli --scan --pattern '*usage:p*'`
  找到帶前綴的 `…usage:pending` / `…usage:processing` 後 `LLEN`;正常情況兩者都接近 0。
- dbap 端最新一筆:`SELECT MAX(created_at) FROM usage_records;` 應該在幾分鐘內。
- 手動補送:`docker compose -f docker-compose.prod.yml run --rm api-app php artisan usage:flush`
  (冪等:dbap 以 `idempotency_key` 去重,重送不會重複計)。

### 5.3 疑似機密外洩

1. **先輪換,再調查**。輪換順序:`INTERNAL_TOKEN`(§5.7)→ DB 密碼 → `APP_KEY`(§5.6)。
2. `git log -p` 找洩漏的提交;注意**刪掉不等於失效**——歷史裡還在,而且金鑰仍然有效。
3. `docker run --rm -v "$PWD:/repo" zricethezav/gitleaks:v8.28.0 detect --source=/repo` 確認清乾淨。

### 5.4 客戶的 API 金鑰外洩

**觸發**:客戶回報金鑰外流、異常事件出現 `multi_ip` / `spike`、或金鑰出現在公開程式碼裡。

1. **立刻輪換,寬限 0**:後台「API Keys → 輪換 → 立刻失效」,或
   ```bash
   # 以 owner session 從後台操作最快;沒有瀏覽器時用 tinker(會留稽核):
   docker compose -f docker-compose.prod.yml exec dbap-app php artisan tinker --execute='
     $k = App\Models\ApiKey::where("key_prefix", "sk_live_XXXX")->firstOrFail();
     $r = app(App\Services\ApiKeyService::class)->rotate($k, 0);
     echo "new prefix: ".$r["key"]->key_prefix.PHP_EOL;'
   ```
   新鑰明文要透過安全管道給客戶(不要貼在 email / 工單裡);tinker 路徑的明文在 `$r["plaintext"]`。
2. **驗證**:用舊金鑰打 `POST /v1/echo` → `401 api_key_expired`。
3. **盤點濫用**:
   ```sql
   SELECT ip_address, COUNT(*) calls, SUM(units) units, MIN(occurred_at), MAX(occurred_at)
   FROM usage_records WHERE api_key_id = ? AND occurred_at >= NOW() - INTERVAL 7 DAY
   GROUP BY ip_address ORDER BY calls DESC;
   ```
4. **事後**:外洩期間的用量要不要計費是商業決定——要減免就作廢 / 重開帳單(稽核會留痕),不要改 `usage_records`。
   建議客戶設 IP 白名單(輪換會沿用舊鑰的白名單)。

### 5.5 管理員帳號疑遭盜用 / 遺失 2FA 裝置

**觸發**:不明登入、稽核出現沒人認領的操作、管理員回報手機遺失。

1. **停權**(當場撤銷所有 session):後台「子管理員 → 停用」;owner 本身出事時由另一位 owner 處理,
   或在主機上 `php artisan agent:reset-2fa <帳號>`(清 2FA + 踢 session + 留稽核)。
2. **盤點**:該 actor 近 7 天的寫入。
   ```sql
   SELECT created_at, action, target_type, target_id, ip_address, meta
   FROM audit_logs WHERE actor_id = ? AND created_at >= NOW() - INTERVAL 7 DAY ORDER BY id;
   ```
   特別看:`agent.permissions`(權限被放大)、`api_key.issue` / `api_key.rotate`(被發了金鑰)、
   `system.settings.update`(webhook 被換成攻擊者的)、`invoice.void` / `invoice.pay`。
3. **復原**:重設密碼、請本人重新綁 2FA(owner 角色會被強制,見 `AUTH_REQUIRE_2FA_ROLES`),
   把上一步找到的變更逐一改回(每一筆都會再留稽核)。
4. **遺失裝置但確認是本人**:有備援碼 → 登入頁直接輸入備援碼;沒有 → `php artisan agent:reset-2fa <帳號>`。
   **先用第二個管道確認求助的人真的是本人**(這個指令本身沒有第二道驗證)。

### 5.6 輪換 `APP_KEY`

`APP_KEY` 加密了 session cookie 與 `agents.totp_secret` / `totp_recovery_codes`。直接換掉 =
所有人被登出 + **所有 2FA 解不開**。Laravel 支援 `APP_PREVIOUS_KEYS`(解密時逐一嘗試),照順序做:

1. 產生新金鑰:`docker compose -f docker-compose.prod.yml run --rm dbap-app php artisan key:generate --show`
2. `.env.prod`:`APP_PREVIOUS_KEYS=<舊的 APP_KEY>`、`APP_KEY=<新的>` → `docker compose -f docker-compose.prod.yml up -d`
3. 先檢查再寫:`... exec dbap-app php artisan secrets:reencrypt --dry-run` → 通過後 `... secrets:reencrypt`
4. **驗證**:有 2FA 的管理員實際登入一次成功。
5. 至少等一個 `SESSION_LIFETIME`(預設 120 分)再從 `.env.prod` 移除 `APP_PREVIOUS_KEYS` 並重啟
   (還沒刷新過 cookie 的使用者需要重新登入,屬預期)。

### 5.7 輪換 `INTERNAL_TOKEN`

dbap 與 api 必須用同一個值,目前只接受單一 token → **換的那一刻兩邊會短暫對不上**:
- 快照 miss 的請求拿到 `503 upstream_unavailable`(不是 401,客戶端會重試);
- 用量回報失敗的批次留在 `usage:processing`,下一輪自動重送,不會遺失。

1. 挑離峰時段。更新 `.env.prod` 與 `.env.prod.api` 的 `INTERNAL_TOKEN`(同一個值)。
2. `docker compose -f docker-compose.prod.yml up -d dbap-app dbap-horizon dbap-scheduler api-app api-horizon`(一次重建,縮短對不上的時間)
3. **驗證**:`bin/smoke-test.sh`;`redis-cli LLEN usage:processing` 幾分鐘內回到 0。

---

## 6. 每季的護欄演練(CD-67)

一個從未觸發的安全機制,跟一個壞掉的安全機制,在資料上看起來完全一樣。

| 演練 | 怎麼做 | 期望 |
|---|---|---|
| 健康檢查真的會擋 | 起一個 `DB_HOST=nonexistent` 的 app 容器 | `/health` 回 503 `{"check":"db"}`,容器 unhealthy |
| migration 護欄真的會擋 | 寫一個含 `dropColumn` 的測試 migration | `bin/check-migrations.sh` 非零離開 |
| APP_DEBUG 守門 | `APP_ENV=production APP_DEBUG=true` 起容器 | 立刻 `FATAL` 退出 |
| 備份真的還原得回來 | `bin/restore-drill.sh` | 關鍵表列數正確;trigger 與 CHECK 都跟著回來 |
| 不變量掃描真的會叫 | 暫時 `ALTER TABLE invoices ALTER CHECK ck_invoices_total_sum NOT ENFORCED` 後塞一筆壞資料 | `db:invariants` 非零離開並推 webhook;**記得改回 ENFORCED 並刪掉那筆** |
| 稽核表真的改不動 | 以應用帳號 `UPDATE audit_logs` | 權限層先擋(1142);繞過權限時 trigger 再擋(1644) |
| DB 只收 TLS 連線 | `mysql --ssl-mode=DISABLED -h127.0.0.1 -ucrm ...` | 3159 `Connections using insecure transport are prohibited` |
