#!/usr/bin/env bash
# 把 MySQL 的 CA 憑證放進共用 volume(既有部署用;新建的資料庫由 init script 自動做)。
#
# 之後在 dbap 的 .env 設:
#   DB_SSL=true
#   MYSQL_ATTR_SSL_CA=/certs/ca.pem
#   DB_SSL_VERIFY=false   # 自簽憑證的 CN 對不上主機名(見 config/database.php 的說明)
set -euo pipefail
cd "$(dirname "$0")/.."
COMPOSE_FILE="${COMPOSE_FILE:-docker-compose.yml}"

docker compose -f "$COMPOSE_FILE" exec -T mysql sh -c 'cp /var/lib/mysql/ca.pem /certs/ca.pem && chmod 644 /certs/ca.pem && ls -l /certs/ca.pem'
echo "==> 驗證 dbap 是否以 TLS 連線"
docker compose -f "$COMPOSE_FILE" exec -T dbap php artisan tinker --execute='
$r = DB::select("SHOW STATUS LIKE \"Ssl_cipher\"");
echo "Ssl_cipher: [".($r[0]->Value ?? "")."]\n";'
