# syntax=docker/dockerfile:1
#
# 正式環境 PHP 映像(dbap / api 共用)。dev 版是 docker/php.Dockerfile(掛原始碼 + artisan serve)。
#
# 兩個 target:
#   app —— php-fpm,跑應用程式(非 root、可搭配唯讀根檔案系統)
#   web —— nginx,只含 public/ 靜態檔,把 .php 轉給 app:9000
#
# 建置(context 是 repo 根目錄,用 APP 選 dbap / api):
#   docker build -f docker/php.prod.Dockerfile --target app --build-arg APP=dbap -t crm-dbap:<sha> .
#   docker build -f docker/php.prod.Dockerfile --target web --build-arg APP=dbap --build-arg PHP_UPSTREAM=dbap-app:9000 -t crm-dbap-web:<sha> .
#
# 基底映像一律釘 digest(不用浮動 tag),取得方式:
#   docker buildx imagetools inspect php:8.4-fpm-alpine --format '{{.Manifest.Digest}}'

# ============ stage: base(執行期基底,vendor 與 app 共用)============
# vendor 階段刻意用同一個基底:composer 官方映像缺 pcntl / redis 等擴充,
# 用 --ignore-platform-req 繞過等於「建置時沒驗證的相依,執行期才炸」。
# 8.4.29 修正 CVE-2026-115560 / CVE-2026-109618 / CVE-2026-109619 等修補;升 patch 時 tag 與 digest 一起換。
FROM php:8.4.29-fpm-alpine@sha256:d17ceb771c11fd5d5afa8c5a520224a0dc21fa9ed86800e5d7d0b5dd53305a8f AS base

# 執行期套件與擴充。建置工具鏈用 --virtual 裝、同一個 RUN 內移除,
# 不讓 gcc / *-dev 留在正式映像(攻擊者無法在容器內編譯 exploit,掃描器也不會長期亮紅燈)。
# fcgi 是 HEALTHCHECK 用的 cgi-fcgi client,體積小,留下。
RUN apk upgrade --no-cache \
    && apk add --no-cache libzip fcgi libpng libjpeg-turbo libwebp freetype \
    && apk add --no-cache --virtual .build-deps $PHPIZE_DEPS libzip-dev linux-headers \
        libpng-dev libjpeg-turbo-dev libwebp-dev freetype-dev \
    && docker-php-ext-configure gd --with-jpeg --with-webp --with-freetype \
    && docker-php-ext-install -j"$(nproc)" pdo_mysql zip pcntl opcache gd \
    && pecl install redis \
    && docker-php-ext-enable redis \
    && pecl clear-cache \
    && apk del --no-network .build-deps

# ============ stage: vendor(建置期,不進正式映像)============
FROM base AS vendor
ARG APP=dbap
COPY --from=composer:2.8@sha256:5248900ab8b5f7f880c2d62180e40960cd87f60149ec9a1abfd62ac72a02577c /usr/bin/composer /usr/bin/composer
WORKDIR /build

# 先只複製 lockfile → 相依沒變時這層可重用
COPY apps/${APP}/composer.json apps/${APP}/composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist --no-interaction --no-progress

# 再帶入原始碼產生 autoload。--classmap-authoritative:正式環境不需要動態掃檔。
COPY apps/${APP}/ ./
RUN composer dump-autoload --no-dev --optimize --classmap-authoritative

# ============ stage: app(正式,php-fpm)============
FROM base AS app
ARG APP=dbap

COPY docker/php/opcache.ini /usr/local/etc/php/conf.d/zz-opcache.ini
COPY docker/php/php.ini /usr/local/etc/php/conf.d/zz-app.ini
COPY docker/php/security.ini /usr/local/etc/php/conf.d/zz-security.ini
COPY docker/php/fpm-pool.conf /usr/local/etc/php-fpm.d/zz-app.conf
COPY --chmod=755 docker/entrypoint.sh /usr/local/bin/entrypoint

WORKDIR /app

# 順序很重要:先放應用程式碼,再放建置階段產出的 vendor。
# 反過來的話 vendor 會被原始碼樹裡的版本蓋掉,多階段建置形同虛設(以為跑 --no-dev,實際含 phpunit)。
COPY --chown=www-data:www-data apps/${APP}/ /app
COPY --from=vendor --chown=www-data:www-data /build/vendor /app/vendor

# 可寫目錄:唯讀根檔案系統下由 volume / tmpfs 掛入,這裡只是把預設結構與權限備好。
RUN mkdir -p storage/framework/cache/data storage/framework/sessions storage/framework/views \
        storage/logs bootstrap/cache \
    && chown -R www-data:www-data storage bootstrap/cache

USER www-data

EXPOSE 9000

# 探測「fpm 真的能處理請求」,不是只看 process 在不在(ping.path 在 fpm-pool.conf 開啟)。
# 應用層相依(DB/Redis/queue)由 orchestrator 打 web 的 /health 檢查,見 docker-compose.prod.yml。
HEALTHCHECK --interval=15s --timeout=3s --start-period=20s --retries=3 \
    CMD REDIRECT_STATUS=true SCRIPT_NAME=/ping SCRIPT_FILENAME=/ping REQUEST_METHOD=GET \
        cgi-fcgi -bind -connect 127.0.0.1:9000 || exit 1

ENTRYPOINT ["entrypoint"]
CMD ["php-fpm"]

# ============ stage: web(正式,nginx)============
FROM nginx:1.29-alpine@sha256:5616878291a2eed594aee8db4dade5878cf7edcb475e59193904b198d9b830de AS web
# fpm 的位址在建置時決定(dbap-app:9000 / api-app:9000),避免執行期還要 envsubst
ARG PHP_UPSTREAM=dbap-app:9000

# 上游 nginx 映像的 alpine 套件常落後於安全更新(trivy 會亮 libssl/libxml2/expat 的 HIGH)。
# 釘 digest 保證可重現,再靠 apk upgrade 補當下的安全修補——兩者不衝突:
# digest 決定「從哪個起點建」,upgrade 決定「補到多新」,build log 兩者都留得下來。
RUN apk upgrade --no-cache

COPY docker/nginx/app.conf /etc/nginx/conf.d/default.conf
COPY docker/nginx/security-headers-api.conf /etc/nginx/snippets/security-headers.conf
RUN sed -i "s|__PHP_UPSTREAM__|${PHP_UPSTREAM}|" /etc/nginx/conf.d/default.conf
# 只帶 public/:PHP 原始碼不需要進 nginx 映像(它不執行 PHP,只轉發給 app:9000)
COPY --from=app /app/public /app/public

# nginx:alpine 預設 master 以 root 起(為了綁 :80)。這裡改綁 :8080 並整個以 nginx 使用者跑,
# pid / 快取路徑改到 /tmp,才能搭配唯讀根檔案系統。
RUN sed -i -e 's|^user .*||' -e 's|^pid .*|pid /tmp/nginx.pid;|' /etc/nginx/nginx.conf
USER nginx
EXPOSE 8080

HEALTHCHECK --interval=15s --timeout=3s --start-period=10s --retries=3 \
    CMD wget -qO- http://127.0.0.1:8080/health >/dev/null || exit 1
