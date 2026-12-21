#!/usr/bin/env bash
# 前端 XSS sink 稽核(FE-01)。在 CI 執行,新增 sink 未標註理由就擋 PR。
#
# 「前端沒有任何一個自己寫的 innerHTML=」是可以自動稽核、可以驗收的安全成果,不是感覺。
# React 預設會轉義插值字串,但下面這些 sink 繞過了那層保護。
#
# 要用某個 sink 時,在同一行或上一行加註解說明理由:
#     // xss-ok: 內容來自 DOMPurify.sanitize(),且只允許 <b><i>
#
# 用法:bin/audit-xss-sinks.sh [目錄...](預設兩個前端的 src/)
set -uo pipefail
cd "$(dirname "$0")/.."

DIRS=("$@")
if [[ ${#DIRS[@]} -eq 0 ]]; then
    DIRS=(apps/front/src apps/front-member/src)
fi

# sink → 為什麼危險 / 安全替代
declare -A SINKS=(
    ['dangerouslySetInnerHTML']='執行任意 HTML/JS。改用文字插值;真的要 HTML 就先過 DOMPurify'
    ['\.innerHTML[[:space:]]*=']='同上。改用 textContent'
    ['\.outerHTML[[:space:]]*=']='同上'
    ['insertAdjacentHTML']='同上。改用 insertAdjacentText / append()'
    ['document\.write']='同上'
    ['\beval[[:space:]]*\(']='任意程式執行。改用 JSON.parse 或查表'
    ['new Function[[:space:]]*\(']='同上'
    ['setTimeout[[:space:]]*\([[:space:]]*["'"'"'`]']='字串形式的 setTimeout 等同 eval'
    ['setInterval[[:space:]]*\([[:space:]]*["'"'"'`]']='字串形式的 setInterval 等同 eval'
    ['javascript:']='javascript: 協定 → 使用者提供的 URL 要驗證協定必為 http/https/mailto'
    ['location[[:space:]]*=[[:space:]]*[^=]']='開放式重新導向(釣魚跳板)。只允許同源相對路徑'
    ['location\.href[[:space:]]*=']='同上'
    ['window\.open[[:space:]]*\(']='同上;另外記得 rel="noopener"'
)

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
    for sink in "${!SINKS[@]}"; do
        # -n 帶行號;排除已標註 xss-ok 的行
        hits=$(grep -rnE --include='*.ts' --include='*.tsx' -- "$sink" "$dir" 2>/dev/null \
            | grep -vE '(const|let|var)[[:space:]]+location[[:space:]]*=' \
            | drop_marked 'xss-ok:' \
            || true)
        if [[ -n "$hits" ]]; then
            echo "✗ 未標註的 sink: $sink"
            echo "    ${SINKS[$sink]}"
            echo "$hits" | sed 's/^/    /'
            fail=1
        fi
    done
done

if [[ $fail -eq 1 ]]; then
    echo
    echo "如果這個用法確實安全,在該行加註解說明理由:// xss-ok: <理由>"
    exit 1
fi

echo "XSS sink 稽核通過(${DIRS[*]})"
