#!/usr/bin/env bash
# 一鍵生成 4 份 .env(根 / dbap / api / front),自動填入「跨檔一致」的隨機密鑰。
# 密鑰只留在本機,不進 git(.env 都 gitignore)。重跑會覆寫,先備份既有 .env。
#
#   bash bin/setup-env.sh          # 生成(已存在則中止)
#   bash bin/setup-env.sh --force  # 覆寫既有 .env(自動備份成 .env.bak)
set -euo pipefail
cd "$(dirname "$0")/.."

FORCE=0
[ "${1:-}" = "--force" ] && FORCE=1

# 跨檔必須一致的兩個值,各生成一次。
MYSQL_PASSWORD="$(openssl rand -hex 16)"
MYSQL_ROOT_PASSWORD="$(openssl rand -hex 16)"
INTERNAL_TOKEN="$(openssl rand -hex 32)"

gen() {   # gen <example> <target>
  local ex="$1" target="$2"
  if [ -f "$target" ] && [ "$FORCE" -eq 0 ]; then
    echo "略過 $target(已存在;要覆寫用 --force)"
    return
  fi
  [ -f "$target" ] && cp "$target" "$target.bak" && echo "已備份 $target → $target.bak"
  cp "$ex" "$target"
  echo "生成 $target"
}

# 用 perl 就地置換 KEY=value(只換等號右邊,避免誤傷)。
set_kv() {   # set_kv <file> <KEY> <value>
  perl -i -pe "s/^(\Q$2\E=).*/\${1}$3/" "$1"
}

gen .env.example .env
set_kv .env MYSQL_PASSWORD "$MYSQL_PASSWORD"
set_kv .env MYSQL_ROOT_PASSWORD "$MYSQL_ROOT_PASSWORD"
set_kv .env INTERNAL_TOKEN "$INTERNAL_TOKEN"

gen apps/dbap/.env.example apps/dbap/.env
set_kv apps/dbap/.env DB_PASSWORD "$MYSQL_PASSWORD"
set_kv apps/dbap/.env INTERNAL_TOKEN "$INTERNAL_TOKEN"

gen apps/api/.env.example apps/api/.env
set_kv apps/api/.env INTERNAL_TOKEN "$INTERNAL_TOKEN"

gen apps/front/.env.example apps/front/.env   # 無密鑰,純 URL

cat <<EOF

✅ .env 生成完畢,密鑰已跨檔對齊(MYSQL_PASSWORD、INTERNAL_TOKEN)。
   下一步:
     docker compose build && docker compose up -d
     docker compose exec dbap php artisan key:generate
     docker compose exec api  php artisan key:generate
     docker compose exec dbap php artisan migrate --seed
     docker compose exec dbap php artisan storage:link
EOF
