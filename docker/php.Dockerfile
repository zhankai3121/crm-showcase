# 給 dbap 與 api 共用的 PHP 開發映像(Laravel + MySQL）
# dev 版:php artisan serve + volume 掛載原始碼;不在此 COPY 程式碼。
# 正式環境另做:php-fpm + nginx(或 Laravel Octane/Swoole)+ opcache。

# 釘修補版 + digest(8.4.29 修正 CVE-2026-115560 等 29 個 CVE)。
FROM php:8.4.29-cli@sha256:d651ca5519da2540f5c7c90488f6e6296a8a768abe6d379a6f53b73d5c413b89

RUN apt-get update && apt-get install -y \
        git unzip libzip-dev libpng-dev libjpeg62-turbo-dev libwebp-dev libfreetype6-dev \
    && rm -rf /var/lib/apt/lists/*

# PHP 擴充:
#   pdo_mysql -> MySQL
#   zip       -> composer 解壓
#   pcntl     -> Horizon 需要(訊號處理)
#   redis     -> 經 pecl
#   gd        -> 上傳圖片重新編碼(去 EXIF / 去夾帶 payload,見 07-資安 SEC-22)
RUN docker-php-ext-configure gd --with-jpeg --with-webp --with-freetype \
    && docker-php-ext-install pdo_mysql zip pcntl gd \
    && pecl install redis \
    && docker-php-ext-enable redis

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

# 與正式映像共用的安全緩解設定(CVE-2026-115560 等,見檔內說明)。build context 是 ./docker。
COPY php/security.ini /usr/local/etc/php/conf.d/zz-security.ini

WORKDIR /app
