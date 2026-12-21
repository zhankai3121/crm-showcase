#!/usr/bin/env bash
# 最小權限資料庫帳號(06-資料庫 C4.1 / DB-11~DB-16)。
#
# 三個帳號,三種爆炸半徑:
#   app       應用執行期。業務表 CRUD,但 **沒有 DDL**,而且 audit_logs 只能 INSERT/SELECT。
#             拿到這組帳密的人改不了 schema、抹不掉足跡。
#   migrator  只在部署窗口用來跑 migration(有 DDL)。平常不出現在任何服務的 .env 裡。
#   backup    只讀 + 備份需要的最小權限。
#
# 為什麼 audit_logs 要用「逐表授權」而不是 REVOKE:MySQL 的權限是累加的,
# 資料庫層的 UPDATE 不會被表層 REVOKE 蓋掉。所以 db 層只給 SELECT/INSERT,
# UPDATE/DELETE 逐表發(audit_logs 除外)。**新增資料表後要重跑本腳本**。
#
# 用法(dev):bin/db-grants.sh
#      (prod):COMPOSE_FILE=docker-compose.prod.yml bin/db-grants.sh
set -euo pipefail

COMPOSE_FILE="${COMPOSE_FILE:-docker-compose.yml}"
DB="${MYSQL_DATABASE:-crm}"
APP_USER="${MYSQL_USER:-crm}"
MIGRATOR_USER="${MYSQL_MIGRATION_USER:-crm_migrator}"
BACKUP_USER="${MYSQL_BACKUP_USER:-crm_backup}"

: "${MYSQL_MIGRATION_PASSWORD:?請設定 MYSQL_MIGRATION_PASSWORD}"
: "${MYSQL_BACKUP_PASSWORD:?請設定 MYSQL_BACKUP_PASSWORD}"

# 稽核表:只增不改不刪(trigger 是第二道,權限是第一道)
APPEND_ONLY_TABLES="audit_logs"

mysql_root() {
  docker compose -f "$COMPOSE_FILE" exec -T mysql \
    sh -c "exec mysql -uroot -p\"\$MYSQL_ROOT_PASSWORD\" --batch --skip-column-names ${1:+-e \"$1\"}"
}

echo "== 盤點 $DB 的資料表"
TABLES=$(mysql_root "SELECT table_name FROM information_schema.tables WHERE table_schema='$DB' AND table_type='BASE TABLE'" 2>/dev/null | grep -v '^$')
echo "$TABLES" | tr '\n' ' ' | fold -w 100
echo

SQL=$(cat <<EOSQL
CREATE USER IF NOT EXISTS '$MIGRATOR_USER'@'%' IDENTIFIED BY '$MYSQL_MIGRATION_PASSWORD';
CREATE USER IF NOT EXISTS '$BACKUP_USER'@'%' IDENTIFIED BY '$MYSQL_BACKUP_PASSWORD';
ALTER USER '$MIGRATOR_USER'@'%' IDENTIFIED BY '$MYSQL_MIGRATION_PASSWORD';
ALTER USER '$BACKUP_USER'@'%' IDENTIFIED BY '$MYSQL_BACKUP_PASSWORD';

-- 先全部收回,再依矩陣重發(這樣重跑本腳本就等於「重新對齊」,而不是不斷疊加)。
-- 注意 MySQL 的 "REVOKE ALL" 沒有 ON 子句:REVOKE ALL PRIVILEGES, GRANT OPTION FROM user。
REVOKE ALL PRIVILEGES, GRANT OPTION FROM '$APP_USER'@'%';

-- 應用:db 層只給 SELECT/INSERT(沒有 DDL、沒有 db 層 UPDATE/DELETE)
GRANT SELECT, INSERT ON \`$DB\`.* TO '$APP_USER'@'%';
EOSQL
)

for t in $TABLES; do
  skip=false
  for a in $APPEND_ONLY_TABLES; do [ "$t" = "$a" ] && skip=true; done
  $skip && continue
  SQL="$SQL
GRANT UPDATE, DELETE ON \`$DB\`.\`$t\` TO '$APP_USER'@'%';"
done

SQL="$SQL

-- migrator:DDL(只在部署窗口使用)
REVOKE ALL PRIVILEGES, GRANT OPTION FROM '$MIGRATOR_USER'@'%';
GRANT ALL PRIVILEGES ON \`$DB\`.* TO '$MIGRATOR_USER'@'%';

-- backup:唯讀 + mysqldump 需要的最小權限
REVOKE ALL PRIVILEGES, GRANT OPTION FROM '$BACKUP_USER'@'%';
GRANT SELECT, LOCK TABLES, SHOW VIEW, TRIGGER ON \`$DB\`.* TO '$BACKUP_USER'@'%';
GRANT PROCESS ON *.* TO '$BACKUP_USER'@'%';

FLUSH PRIVILEGES;"

echo "== 套用權限矩陣"
docker compose -f "$COMPOSE_FILE" exec -T mysql \
  sh -c 'exec mysql -uroot -p"$MYSQL_ROOT_PASSWORD"' <<< "$SQL"

echo "== 結果"
for u in "$APP_USER" "$MIGRATOR_USER" "$BACKUP_USER"; do
  echo "--- $u"
  docker compose -f "$COMPOSE_FILE" exec -T mysql \
    sh -c "exec mysql -uroot -p\"\$MYSQL_ROOT_PASSWORD\" --batch --skip-column-names -e \"SHOW GRANTS FOR '$u'@'%'\"" 2>/dev/null \
    | sed 's/ TO .*//' | sort -u | head -8
done
echo
echo "完成。應用帳號沒有 DDL、對 $APPEND_ONLY_TABLES 只能 INSERT/SELECT。"
echo "新增資料表之後要重跑本腳本(新表預設只有 SELECT/INSERT)。"
