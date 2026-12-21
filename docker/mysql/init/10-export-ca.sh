#!/bin/bash
# 把 MySQL 自動產生的 CA 憑證放到共用 volume,讓應用容器能用它建立 TLS 連線(DB-21)。
#
# MySQL 8 初始化時會自簽一組憑證放在 datadir。應用要走 TLS 就得拿得到 CA,
# 但把整個 datadir 掛進應用容器等於把所有資料表檔案送出去 —— 所以只複製這一個檔。
#
# 只有「資料目錄是空的」時才會跑(官方映像的 init 機制)。既有部署請改跑 bin/db-tls-setup.sh。
set -e
if [ -d /certs ]; then
    cp /var/lib/mysql/ca.pem /certs/ca.pem
    chmod 644 /certs/ca.pem
    echo "[init] ca.pem 已複製到 /certs"
fi
