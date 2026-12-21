#!/usr/bin/env bash
# 原生 SQL 字串拼接稽核(06-資料庫 DB-45)。在 CI 執行,新增拼接未標註理由就擋 PR。
#
# Eloquent / query builder 預設走 binding,安全。但 *Raw() 與 DB::select() 這類
# 收「一段 SQL 字串」的入口不會幫你轉義——只要那段字串裡出現變數插值,
# 就要停下來確認插的是不是使用者可控的值。
#
# 確認安全時,在同一行或上一行加註解說明理由:
#     // sql-ok: 插的是本檔常數,沒有任何請求輸入
#
# 用法:bin/audit-sql-injection.sh [目錄...](預設兩個 Laravel app 的 app/)
set -uo pipefail
cd "$(dirname "$0")/.."

DIRS=("$@")
if [[ ${#DIRS[@]} -eq 0 ]]; then
    DIRS=(apps/dbap/app apps/api/app)
fi

# 收 SQL 字串的入口
SINKS='DB::(select|selectOne|statement|unprepared|raw)|->(whereRaw|orWhereRaw|selectRaw|orderByRaw|havingRaw|groupByRaw|joinSub)\('

# 過濾掉已標註的行:同一行有標記,或「上一行」是標記註解。
drop_marked() {
    local marker="$1" line file lineno
    while IFS= read -r line; do
        [[ -z "$line" ]] && continue
        case "$line" in *"$marker"*) continue ;; esac
        file="${line%%:*}"
        lineno="${line#*:}"; lineno="${lineno%%:*}"
        if [[ "$lineno" =~ ^[0-9]+$ ]] && [[ $lineno -gt 1 ]] \
            && sed -n "$((lineno - 1))p" "$file" 2>/dev/null | grep -q "$marker"; then
            continue
        fi
        printf '%s\n' "$line"
    done
}

fail=0
for dir in "${DIRS[@]}"; do
    [[ -d "$dir" ]] || continue
    # 只抓「同一行內同時出現 SQL 入口與字串插值」的情形:"...{$x}..." 或 '...'.$x
    hits=$(grep -rnE --include='*.php' -- "($SINKS)" "$dir" 2>/dev/null \
        | grep -E '\{\$|\}\.|\.[[:space:]]*\$[A-Za-z_]' \
        | drop_marked 'sql-ok:' \
        || true)
    if [[ -n "$hits" ]]; then
        echo "✗ 未標註的 SQL 字串拼接:"
        echo "$hits" | sed 's/^/    /'
        fail=1
    fi
done

if [[ $fail -eq 1 ]]; then
    echo
    echo "改用 binding(第二個參數的 ? 佔位)。確認安全時在該行加註解:// sql-ok: <理由>"
    exit 1
fi

echo "SQL 拼接稽核通過(${DIRS[*]})"
