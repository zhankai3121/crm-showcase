#!/usr/bin/env bash
# MySQL 每日備份(單機部署)。搭配 bin/restore-drill.sh —— 沒有驗證過還原的備份不算備份。
#
# 用法(建議 host cron 每日 03:00):
#   BACKUP_DIR=/srv/crm-backups BACKUP_PASSPHRASE=... bin/backup-db.sh
#   GPG_RECIPIENT=ops@example.com BACKUP_DIR=... bin/backup-db.sh   # 公鑰加密
#
# 加密是預設要求(06-資料庫 DB-35):備份是「整個資料庫的一份可攜副本」,
# 它外洩等於資料庫外洩,而且沒有任何存取控制擋在前面。金鑰**不要**跟備份放同一台機器。
# 真的要留明文請顯式設 ALLOW_PLAINTEXT_BACKUP=1(僅限本機測試)。
#
# 保留策略:預設保留 14 份;異地複本另外靠 rclone/rsync 推走(本腳本不做,避免把
# 遠端憑證帶進這裡)。
set -euo pipefail
cd "$(dirname "$0")/.."

COMPOSE_FILE="${COMPOSE_FILE:-docker-compose.prod.yml}"
BACKUP_DIR="${BACKUP_DIR:-./build/backups}"
KEEP="${KEEP:-14}"
STAMP="$(date -u +%Y%m%dT%H%M%SZ)"

if [[ -z "${BACKUP_PASSPHRASE:-}" && -z "${GPG_RECIPIENT:-}" && "${ALLOW_PLAINTEXT_BACKUP:-0}" != "1" ]]; then
    echo "✗ 沒有設定備份加密(BACKUP_PASSPHRASE 或 GPG_RECIPIENT)。" >&2
    echo "  備份外洩 = 資料庫外洩,而且沒有任何存取控制擋在前面(DB-35)。" >&2
    echo "  僅限本機測試時可用 ALLOW_PLAINTEXT_BACKUP=1 明示略過。" >&2
    exit 1
fi

mkdir -p "$BACKUP_DIR"
plain="$BACKUP_DIR/crm-$STAMP.sql.gz"

# 備份帳號(最小權限,見 bin/db-grants.sh);沒設定時退回 root 並提醒。
if [[ -n "${MYSQL_BACKUP_PASSWORD:-}" ]]; then
    DUMP_USER="${MYSQL_BACKUP_USER:-crm_backup}"
    DUMP_PASS="$MYSQL_BACKUP_PASSWORD"
else
    echo "!  未設定 MYSQL_BACKUP_PASSWORD,改用 root 備份(DB-16:備份不該用超級帳號)" >&2
    DUMP_USER="root"
    DUMP_PASS=""
fi

echo "==> dump → $plain(帳號 $DUMP_USER)"
# --single-transaction:InnoDB 一致性快照,不鎖表
# --routines --triggers:結構完整,還原後不缺東西(append-only trigger 也在裡面)
# 刻意不加 --events:那需要 EVENT 權限,而 EVENT 權限等於可以新增/刪除排程事件,
# 給備份帳號太多。本專案不使用 MySQL EVENT,db:invariants 會盯著「有沒有人開始用」。
docker compose -f "$COMPOSE_FILE" exec -T \
    -e DUMP_USER="$DUMP_USER" -e DUMP_PASS="$DUMP_PASS" mysql \
    sh -c 'exec mysqldump --single-transaction --quick --routines --triggers \
        --default-character-set=utf8mb4 -u"$DUMP_USER" -p"${DUMP_PASS:-$MYSQL_ROOT_PASSWORD}" "$MYSQL_DATABASE"' \
    | gzip -9 > "$plain"

# 先驗證再加密:加密後就看不見內容了,那時才發現 dump 是壞的已經太晚。
# 驗證用內容判斷,不用檔案大小:空資料庫的 schema dump 壓縮後可能只有幾 KB,
# 但「mysqldump 中途失敗」的檔案同樣不大——分辨兩者要看 dump 有沒有跑完。
tables=$(gunzip -c "$plain" | grep -c '^CREATE TABLE' || true)
if ! gunzip -c "$plain" | tail -5 | grep -q 'Dump completed'; then
    echo "✗ dump 沒有結尾標記,代表 mysqldump 中途失敗" >&2
    rm -f "$plain"
    exit 1
fi
if [[ "$tables" -lt 10 ]]; then
    echo "✗ dump 只有 $tables 張表,少於預期" >&2
    rm -f "$plain"
    exit 1
fi

out="$plain"
if [[ -n "${GPG_RECIPIENT:-}" ]]; then
    echo "==> 公鑰加密($GPG_RECIPIENT)"
    gpg --batch --yes --encrypt --recipient "$GPG_RECIPIENT" "$plain"
    out="$plain.gpg"
elif [[ -n "${BACKUP_PASSPHRASE:-}" ]]; then
    echo "==> 對稱加密(AES-256)"
    # -pbkdf2 -iter:別讓通行碼被字典攻擊直接打穿
    openssl enc -aes-256-cbc -pbkdf2 -iter 200000 -salt \
        -pass env:BACKUP_PASSPHRASE -in "$plain" -out "$plain.enc"
    out="$plain.enc"
fi

if [[ "$out" != "$plain" ]]; then
    shred -u "$plain" 2>/dev/null || rm -f "$plain"
fi

echo "==> ok: $out($tables 張表,$(( $(stat -c %s "$out") / 1024 )) KiB)"

echo "==> 清理舊備份(保留最新 $KEEP 份)"
ls -1t "$BACKUP_DIR"/crm-*.sql.gz* 2>/dev/null | tail -n "+$((KEEP + 1))" | xargs -r rm -f

echo "提醒:備份沒有還原演練就不算備份 —— 每季跑一次 bin/restore-drill.sh"
