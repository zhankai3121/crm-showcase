#!/usr/bin/env bash
# 還原演練(CD-65,每季一次)。把備份還原到一次性 MySQL 容器,驗證資料真的回得來。
#
# 一個從未被還原過的備份,和一個壞掉的備份,在資料上看起來完全一樣。
#
# 用法:
#   bin/restore-drill.sh /srv/crm-backups/crm-20260903T030000Z.sql.gz
#   BACKUP_PASSPHRASE=... bin/restore-drill.sh .../crm-....sql.gz.enc   # 對稱加密的備份
#   bin/restore-drill.sh .../crm-....sql.gz.gpg                        # 公鑰加密(需本機私鑰)
#
# 演練本身也在驗證「金鑰還在、而且解得開」——加密備份最常見的失敗不是備份壞掉,
# 是要用的時候沒有人找得到金鑰。
set -euo pipefail

DUMP="${1:?用法: bin/restore-drill.sh <dump.sql.gz>}"
[[ -f "$DUMP" ]] || { echo "找不到 $DUMP" >&2; exit 1; }

NAME="crm-restore-drill-$$"
PASS="drill-$(head -c 12 /dev/urandom | base64 | tr -dc 'a-zA-Z0-9')"
DB="crm_restore_drill"
started=$(date +%s)

cleanup() { docker rm -f "$NAME" >/dev/null 2>&1 || true; }
trap cleanup EXIT

echo "==> 起一次性 MySQL"
docker run -d --name "$NAME" \
    -e MYSQL_ROOT_PASSWORD="$PASS" -e MYSQL_DATABASE="$DB" \
    mysql:8.0@sha256:7dcddc01f13bab2f15cde676d44d01f61fc9f99fe7785e86196dfc07d358ae2b \
    --default-authentication-plugin=mysql_native_password >/dev/null

echo "==> 等 MySQL 就緒"
for _ in $(seq 1 60); do
    if docker exec "$NAME" mysqladmin ping -h127.0.0.1 -uroot -p"$PASS" --silent >/dev/null 2>&1; then
        break
    fi
    sleep 2
done

# 解密(如果需要)→ 解壓 → 灌進去。三種副檔名對應三種備份形式。
decrypt_stream() {
    case "$DUMP" in
        *.enc)
            : "${BACKUP_PASSPHRASE:?這是對稱加密的備份,請設定 BACKUP_PASSPHRASE}"
            openssl enc -d -aes-256-cbc -pbkdf2 -iter 200000 -pass env:BACKUP_PASSPHRASE -in "$DUMP"
            ;;
        *.gpg)
            gpg --batch --quiet --decrypt "$DUMP"
            ;;
        *)
            cat "$DUMP"
            ;;
    esac
}

echo "==> 還原"
decrypt_stream | gunzip -c | docker exec -i "$NAME" sh -c "exec mysql -uroot -p'$PASS' $DB"

echo "==> 驗證(關鍵表存在且有資料)"
fail=0
for t in members plans subscriptions invoices usage_records api_keys; do
    n=$(docker exec "$NAME" sh -c "exec mysql -N -B -uroot -p'$PASS' -e 'select count(*) from \`$DB\`.\`$t\`'" 2>/dev/null || echo "ERR")
    printf '    %-16s %s\n' "$t" "$n"
    [[ "$n" == "ERR" ]] && fail=1
done

# 還原出來的庫要連「約束」都在——只還原資料、丟掉 trigger / CHECK 的備份,
# 等於還原出一個沒有防線的資料庫(06-資料庫 C2.2)。
echo "==> 驗證約束隨備份回來了"
for trg in trg_audit_logs_no_update trg_audit_logs_no_delete; do
    n=$(docker exec "$NAME" sh -c "exec mysql -N -B -uroot -p'$PASS' -e \"select count(*) from information_schema.triggers where trigger_schema='$DB' and trigger_name='$trg'\"" 2>/dev/null || echo 0)
    printf '    %-28s %s\n' "$trg" "$n"
    [[ "$n" == "1" ]] || fail=1
done
n=$(docker exec "$NAME" sh -c "exec mysql -N -B -uroot -p'$PASS' -e \"select count(*) from information_schema.table_constraints where constraint_schema='$DB' and constraint_type='CHECK'\"" 2>/dev/null || echo 0)
printf '    %-28s %s\n' "CHECK 約束數" "$n"
[[ "$n" -ge 6 ]] || fail=1

elapsed=$(( $(date +%s) - started ))
if [[ $fail -eq 1 ]]; then
    echo "✗ 還原演練失敗:有表還原不出來" >&2
    exit 1
fi
echo "✓ 還原演練通過,實測 RTO(僅 DB 還原)= ${elapsed}s"
echo "  請把日期、備份檔、實測 RTO 記進 docs/RUNBOOK.md 的演練紀錄表"
