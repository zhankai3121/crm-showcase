# syntax=docker/dockerfile:1
#
# 正式環境前端映像(front / front-member 共用)。dev 是 vite dev server;
# 正式改成「build 出靜態檔 → nginx 服務」,理由:
#   - dev server 不是 HTTP 伺服器,沒有安全標頭、沒有快取控制、會吐原始碼與 sourcemap
#   - 目前對外網域(Cloudflare Tunnel)直接指到 vite dev server,等於把開發工具放上外網
#
# 建置(context 是 repo 根目錄):
#   docker build -f docker/front.prod.Dockerfile --build-arg APP=front \
#     --build-arg DBAP_UPSTREAM=dbap-web:8080 -t crm-front:<sha> .

# ============ stage: build ============
# 22.23.4 修正 2026-10 Node 安全更新(含 CVE-2026-111497 Brotli 越界寫入)。
FROM node:22.23.4-alpine@sha256:fe4f6d74e20370acb04ad889077d14d0f64a9c8ea6a42bc60cddf1e844699914 AS build
ARG APP=front
WORKDIR /app

COPY apps/${APP}/package.json apps/${APP}/package-lock.json ./
RUN npm ci

COPY apps/${APP}/ ./
# Vite 會把 import.meta.env 烘進產物 → 前端「不能」在這裡吃執行期機密。
# 正式環境一律走同網域相對路徑(由下面的 nginx 轉給 dbap),所以不需要注入任何 URL。
RUN npm run build

# ============ stage: serve ============
FROM nginx:1.29-alpine@sha256:5616878291a2eed594aee8db4dade5878cf7edcb475e59193904b198d9b830de AS serve
ARG APP=front
# dbap 的位址在建置時決定;前端只轉自己需要的前綴(天然白名單,/internal/* 從外面碰不到)
ARG DBAP_UPSTREAM=dbap-web:8080
ARG API_PREFIX=/admin

# 上游 nginx 映像的 alpine 套件常落後於安全更新(trivy 會亮 libssl/libxml2/expat 的 HIGH)。
# 釘 digest 保證可重現,再靠 apk upgrade 補當下的安全修補——兩者不衝突:
# digest 決定「從哪個起點建」,upgrade 決定「補到多新」,build log 兩者都留得下來。
RUN apk upgrade --no-cache

COPY docker/nginx/front.conf /etc/nginx/conf.d/default.conf
COPY docker/nginx/security-headers-spa.conf /etc/nginx/snippets/security-headers.conf
RUN sed -i "s|__DBAP_UPSTREAM__|${DBAP_UPSTREAM}|g; s|__API_PREFIX__|${API_PREFIX}|g" \
        /etc/nginx/conf.d/default.conf \
    && sed -i -e 's|^user .*||' -e 's|^pid .*|pid /tmp/nginx.pid;|' /etc/nginx/nginx.conf

COPY --from=build /app/dist /usr/share/nginx/html

USER nginx
EXPOSE 8080

HEALTHCHECK --interval=15s --timeout=3s --start-period=10s --retries=3 \
    CMD wget -qO- http://127.0.0.1:8080/healthz >/dev/null || exit 1
