#!/usr/bin/env bash
# 部署後煙霧測試(CD-44)。關鍵路徑自動驗證通過,才算部署成功。
#
# 用法:
#   bin/smoke-test.sh                              # 對 docker-compose.prod.yml 的服務
#   COMPOSE_FILE=docker-compose.yml bin/smoke-test.sh
#
# 在 compose 網路「內部」跑(--entrypoint sh 跳過應用的 entrypoint),
# 所以正式環境不必為了測試把埠公開到 host。
set -euo pipefail
cd "$(dirname "$0")/.."

COMPOSE_FILE="${COMPOSE_FILE:-docker-compose.prod.yml}"
SERVICE="${SERVICE:-dbap-app}"

# shellcheck disable=SC2016
docker compose -f "$COMPOSE_FILE" run --rm --no-deps -T --entrypoint sh "$SERVICE" -c '
set -u
fail=0

# busybox wget:-S 會把回應標頭印到 stderr,取最後一行 HTTP 狀態
status() { wget -S -q -O /dev/null --timeout=10 "$1" 2>&1 | awk "/^  HTTP\//{c=\$2} END{print c+0}"; }
body()   { wget -q -O - --timeout=10 "$1" 2>/dev/null || true; }
headers(){ wget -S -q -O /dev/null --timeout=10 "$1" 2>&1 || true; }

check() {  # check <名稱> <實際> <期望>
    if [ "$2" = "$3" ]; then
        printf "  ✓ %-38s %s\n" "$1" "$2"
    else
        printf "  ✗ %-38s 得到 %s,期望 %s\n" "$1" "$2" "$3"
        fail=1
    fi
}

echo "== 健康檢查(相依真的通)"
check "dbap /health"        "$(body http://dbap-web:8080/health)" "{\"status\":\"ok\"}"
check "api /health"         "$(body http://api-web:8080/health)"  "{\"status\":\"ok\"}"

echo "== 前端"
check "front 首頁"          "$(status http://front:8080/)"         "200"
check "front-member 首頁"   "$(status http://front-member:8080/)"  "200"

echo "== 前端 → dbap 轉發(401 = 通了但沒帶憑證;502 = 轉發壞了)"
check "front /admin/members"        "$(status http://front:8080/admin/members)"      "401"
check "front-member /member/overview" "$(status http://front-member:8080/member/overview)" "401"

echo "== 安全標頭 / 敏感路徑"
headers http://front:8080/ | grep -qi "X-Content-Type-Options: nosniff" \
    && printf "  ✓ %-38s %s\n" "nosniff 標頭" "在" \
    || { printf "  ✗ %-38s\n" "nosniff 標頭缺失"; fail=1; }
headers http://dbap-web:8080/ | grep -qi "X-Powered-By" \
    && { printf "  ✗ %-38s\n" "X-Powered-By 版本指紋外洩"; fail=1; } \
    || printf "  ✓ %-38s %s\n" "無 X-Powered-By" "ok"
check "dbap /.env 不可達"   "$(status http://dbap-web:8080/.env)"  "404"

# SEC-21:session cookie 三件套。正式環境是 HTTPS(邊緣終結),少了 Secure
# 就可能在降級連線上以明文送出;少了 HttpOnly,一個 XSS 就整包帶走。
cookie=$(headers http://front:8080/admin/csrf-cookie | grep -i "set-cookie:.*session" || true)
case "$cookie" in
    *ecure*) printf "  ✓ %-38s %s\n" "session cookie Secure" "在" ;;
    *)       printf "  ✗ %-38s(設定 SESSION_SECURE_COOKIE=true)\n" "session cookie 缺 Secure"; fail=1 ;;
esac
case "$cookie" in
    *ttponly*) printf "  ✓ %-38s %s\n" "session cookie HttpOnly" "在" ;;
    *)         printf "  ✗ %-38s\n" "session cookie 缺 HttpOnly"; fail=1 ;;
esac

exit $fail
'
