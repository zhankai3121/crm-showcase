#!/bin/sh
# 正式環境容器啟動腳本(dbap / api 共用)。
#
# 做三件事:① 拒絕明顯危險的設定組合 ② 執行期(env 注入之後)才做設定快取 ③ 交棒給 CMD。
# 刻意「不」做的事:migration。放這裡的話擴到 N 個容器就有 N 個並發 migration,
# 失敗的容器還會 crash loop——migration 是部署管線裡獨立、只跑一次的一步(見 docs/RUNBOOK.md)。
set -e

# --- 硬性檢查:正式環境開 debug 等於每個 500 都洩漏一次完整環境變數 ---
if [ "${APP_ENV}" = "production" ] && [ "${APP_DEBUG}" = "true" ]; then
    echo "FATAL: APP_DEBUG must be false in production" >&2
    exit 1
fi

if [ -z "${APP_KEY}" ]; then
    echo "FATAL: APP_KEY is not set (secrets must be injected at runtime)" >&2
    exit 1
fi

# --- 可寫目錄:storage 掛的是 volume/tmpfs,內容可能是空的 ---
# Laravel 不會自己建 framework/views,少了它 view:cache 與第一個請求就會炸。
mkdir -p storage/framework/cache/data storage/framework/sessions storage/framework/views \
         storage/logs bootstrap/cache

# --- 設定快取:一定要在這裡跑,不能在 build 階段 ---
# config:cache 會把「當下環境的 env 值」烘進快取檔;build 時沒有正式環境的 env,
# 烘進去的是空值,而且之後執行期注入的環境變數會被完全忽略。
if [ "${SKIP_CONFIG_CACHE}" != "1" ]; then
    php artisan config:cache
    php artisan route:cache
    php artisan view:cache
fi

exec "$@"
