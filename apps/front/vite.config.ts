import { defineConfig } from 'vite'
import react from '@vitejs/plugin-react'
import path from 'node:path'

// https://vite.dev/config/
export default defineConfig({
  plugins: [react()],
  resolve: {
    alias: { '@': path.resolve(__dirname, './src') },
  },
  server: {
    host: true,        // Docker 內 HMR 需要(apps/front/CLAUDE.md §5)
    port: 5173,        // 容器內固定 5173;host 衝突由 docker-compose.override.yml 映到 15173
    allowedHosts: (process.env.VITE_ALLOWED_HOSTS ?? '').split(',').map((h) => h.trim()).filter(Boolean),
    // dbap 不上外網:瀏覽器打同網域相對路徑,由 Vite 在 docker 網內轉給 dbap。
    // 只轉這幾個前綴 = 天然白名單(/internal/* 等從外面碰不到)。
    // xfwd:附上 X-Forwarded-* 讓 dbap(TRUSTED_PROXIES)取得真實客戶端 IP(登入 throttle / audit)。
    proxy: {
      '/admin': { target: 'http://dbap:8000', xfwd: true },
      '/storage': { target: 'http://dbap:8000', xfwd: true },   // 品牌 logo / icon 圖檔
    },
    // HMR websocket 走不過 tunnel 的 :5173(頁面照常可用,只是遠端看不到熱更新);
    // 純遠端開發時可改 hmr: { protocol: 'wss', host: 'crm-agent.example.com', clientPort: 443 },
    // 但那會弄壞 localhost 的 HMR,故預設不開。
  },
})
