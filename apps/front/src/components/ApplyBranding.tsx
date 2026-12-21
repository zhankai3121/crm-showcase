import { useEffect } from 'react'
import { useBranding } from '@/lib/branding'

// 套用瀏覽器標題 + favicon。掛在 App 頂層一次。
// 單獨一個檔:hook 與元件混在同一個檔會讓 Vite 的 fast refresh 失效
// (檔案同時匯出元件與非元件時,整個模組會被重新載入而不是熱替換)。

export function ApplyBranding() {
  const { fullName, iconUrl } = useBranding()

  useEffect(() => {
    document.title = fullName
  }, [fullName])

  useEffect(() => {
    if (!iconUrl) return
    let link = document.querySelector<HTMLLinkElement>("link[rel='icon']")
    if (!link) {
      link = document.createElement('link')
      link.rel = 'icon'
      document.head.appendChild(link)
    }
    link.href = iconUrl
  }, [iconUrl])

  return null
}
