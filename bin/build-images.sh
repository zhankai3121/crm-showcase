#!/usr/bin/env bash
# 建置正式環境映像(dbap / api / front / front-member),並做供應鏈檢查。
#
# 用法:
#   bin/build-images.sh              # tag = 當前 git sha
#   IMAGE_TAG=v1.2.3 bin/build-images.sh
#   SKIP_SCAN=1 bin/build-images.sh  # 只建置(本機快速迭代;CI 不得跳過)
#
# 掃描(需要 docker;工具用官方映像跑,不必裝在 host):
#   trivy —— 弱點 + 機密 + 設定,High/Critical 擋
#   syft  —— SBOM(CD-17:缺 SBOM 擋部署),輸出到 build/sbom/
set -euo pipefail
cd "$(dirname "$0")/.."

IMAGE_TAG="${IMAGE_TAG:-$(git rev-parse --short=12 HEAD)}"
echo "IMAGE_TAG=$IMAGE_TAG"

build() {   # build <target> <image> <dockerfile> <build-args...>
    local target="$1" image="$2" dockerfile="$3"; shift 3
    echo "==> $image:$IMAGE_TAG"
    docker build -f "$dockerfile" --target "$target" -t "$image:$IMAGE_TAG" "$@" .
}

build app "crm-dbap"        docker/php.prod.Dockerfile   --build-arg APP=dbap
build web "crm-dbap-web"    docker/php.prod.Dockerfile   --build-arg APP=dbap --build-arg PHP_UPSTREAM=dbap-app:9000
build app "crm-api"         docker/php.prod.Dockerfile   --build-arg APP=api
build web "crm-api-web"     docker/php.prod.Dockerfile   --build-arg APP=api  --build-arg PHP_UPSTREAM=api-app:9000
build serve "crm-front"        docker/front.prod.Dockerfile --build-arg APP=front        --build-arg API_PREFIX=/admin  --build-arg DBAP_UPSTREAM=dbap-web:8080
build serve "crm-front-member" docker/front.prod.Dockerfile --build-arg APP=front-member --build-arg API_PREFIX=/member --build-arg DBAP_UPSTREAM=dbap-web:8080

IMAGES=(crm-dbap crm-dbap-web crm-api crm-api-web crm-front crm-front-member)

if [[ "${SKIP_SCAN:-0}" == "1" ]]; then
    echo "SKIP_SCAN=1 → 跳過掃描(CI 不得跳過)"
    exit 0
fi

mkdir -p build/sbom

for img in "${IMAGES[@]}"; do
    echo "==> trivy $img:$IMAGE_TAG"
    docker run --rm -v /var/run/docker.sock:/var/run/docker.sock \
        -v "$HOME/.cache/trivy:/root/.cache" \
        aquasec/trivy:latest image --quiet --exit-code 1 --severity HIGH,CRITICAL \
        --scanners vuln,secret --ignore-unfixed "$img:$IMAGE_TAG"

    echo "==> sbom $img:$IMAGE_TAG"
    docker run --rm -v /var/run/docker.sock:/var/run/docker.sock \
        anchore/syft:latest "$img:$IMAGE_TAG" -o spdx-json \
        > "build/sbom/$img-$IMAGE_TAG.spdx.json"
done

# 映像裡不該有機密或原始碼歷史(白名單 .dockerignore 的實際驗證,不是相信它)
for img in crm-dbap crm-api; do
    echo "==> 檢查 $img 映像內是否夾帶機密"
    cid=$(docker create "$img:$IMAGE_TAG")
    # 只看應用目錄(app/)與任何位置的 .git / .ssh。
    # 不能無條件抓 *.pem:基底映像的 /etc/ssl/certs 全是 CA 憑證,那是正常的。
    if docker export "$cid" | tar -tf - \
        | grep -Ei '^app/.*(\.env$|\.pem$|\.key$|\.p12$|\.sqlite$)|(^|/)\.git/|(^|/)\.ssh/'; then
        docker rm "$cid" >/dev/null
        echo "✗ $img 映像內含機密或 .git,檢查 .dockerignore" >&2
        exit 1
    fi
    docker rm "$cid" >/dev/null
done

# PHP 執行環境的安全基準(實際讀映像內生效的值,不是相信 Dockerfile):
#   - 版本 >= 8.4.27(CVE-2026-109618 / CVE-2026-109619)
#   - session.upload_progress.enabled 關閉(CVE-2026-115560 緩解,見 docker/php/security.ini)
#   - FPM pool 用 php_admin_value 鎖住同一設定,且設定檔語法正確
for img in crm-dbap crm-api; do
    echo "==> 檢查 $img 的 PHP 安全基準"
    docker run --rm --entrypoint php "$img:$IMAGE_TAG" -r '
        $ok = version_compare(PHP_VERSION, "8.4.27", ">=") && ! ini_get("session.upload_progress.enabled");
        echo "PHP ", PHP_VERSION, " session.upload_progress.enabled=", var_export(ini_get("session.upload_progress.enabled"), true), PHP_EOL;
        exit($ok ? 0 : 1);' \
        || { echo "✗ $img:PHP 版本過舊或 session.upload_progress 仍開啟" >&2; exit 1; }
    docker run --rm --entrypoint sh "$img:$IMAGE_TAG" -c \
        "php-fpm -t 2>&1 && grep -Eq '^php_admin_value\[session\.upload_progress\.enabled\] *= *0' /usr/local/etc/php-fpm.d/zz-app.conf" \
        || { echo "✗ $img:FPM 設定無效或缺少 php_admin_value[session.upload_progress.enabled]" >&2; exit 1; }
done

echo "全部映像建置 + 掃描完成,SBOM 在 build/sbom/"
