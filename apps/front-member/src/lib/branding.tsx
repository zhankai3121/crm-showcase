import { createContext, useContext, useEffect, useState, type ReactNode } from 'react'
import { api } from '@/lib/api'

export interface Branding {
  namePrimary: string
  nameSecondary: string
  /** 主站名 + 副站名(例:「Tony 會員系統」)。 */
  fullName: string
  logoUrl: string | null
  iconUrl: string | null
  /** 登入頁要不要顯示「使用 Google 登入」(後端判斷:broker 已設定且本網域是註冊的 redirect 網域)。 */
  googleLogin: boolean
}

interface BrandingResponse {
  name_primary: string
  name_secondary: string
  logo_url: string | null
  icon_url: string | null
  google_login: boolean
}

const fallback: Branding = {
  namePrimary: 'CRM',
  nameSecondary: '',
  fullName: 'CRM',
  logoUrl: null,
  iconUrl: null,
  googleLogin: false,
}

const BrandingContext = createContext<Branding>(fallback)

// 會員系統外觀(主/副站名 + logo + icon)。公開端點,登入前可讀。抓一次後設標題 + favicon。
export function BrandingProvider({ children }: { children: ReactNode }) {
  const [branding, setBranding] = useState<Branding>(fallback)

  useEffect(() => {
    api
      .get<BrandingResponse>('/branding')
      .then((r) => {
        const primary = r.data.name_primary || 'CRM'
        const secondary = r.data.name_secondary || ''
        setBranding({
          namePrimary: primary,
          nameSecondary: secondary,
          fullName: secondary ? `${primary} ${secondary}` : primary,
          logoUrl: r.data.logo_url ? r.data.logo_url : null,
          iconUrl: r.data.icon_url ? r.data.icon_url : null,
          googleLogin: r.data.google_login === true,
        })
      })
      .catch(() => setBranding(fallback))
  }, [])

  useEffect(() => {
    document.title = branding.fullName
  }, [branding.fullName])

  useEffect(() => {
    if (!branding.iconUrl) return
    let link = document.querySelector<HTMLLinkElement>("link[rel='icon']")
    if (!link) {
      link = document.createElement('link')
      link.rel = 'icon'
      document.head.appendChild(link)
    }
    link.href = branding.iconUrl
  }, [branding.iconUrl])

  return <BrandingContext.Provider value={branding}>{children}</BrandingContext.Provider>
}

// eslint-disable-next-line react-refresh/only-export-components
export function useBranding(): Branding {
  return useContext(BrandingContext)
}
