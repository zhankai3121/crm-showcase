// 共用設定。所有參數走環境變數,腳本本身不放任何金鑰。
import { fail } from 'k6'

export const API_URL = (__ENV.API_URL || 'http://localhost:18001').replace(/\/$/, '')
export const API_KEY = __ENV.API_KEY || ''

export function headers() {
  if (!API_KEY) fail('請設定 API_KEY(用專門給壓測的測試訂閱發一把,別用客戶的)')
  return { Authorization: `Bearer ${API_KEY}`, 'Content-Type': 'application/json' }
}
