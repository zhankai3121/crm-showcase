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
    host: true,        // Docker 內 HMR 需要
    port: 5174,        // 容器內固定 5174(避開 front 的 5173);host 由 docker-compose.override.yml 映到 15174
    allowedHosts: (process.env.VITE_ALLOWED_HOSTS ?? '').split(',').map((h) => h.trim()).filter(Boolean),
    // dbap 不上外網:瀏覽器打同網域相對路徑,由 Vite 在 docker 網內轉給 dbap(只轉這些前綴)。
    proxy: {
      '/member': { target: 'http://dbap:8000', xfwd: true },
      '/storage': { target: 'http://dbap:8000', xfwd: true },   // 品牌 logo / icon 圖檔
    },
  },
})
