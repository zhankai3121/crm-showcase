import { useQuery } from '@tanstack/react-query'
import { api } from '@/lib/api'

export interface Branding {
  namePrimary: string
  nameSecondary: string
  /** 主站名 + 副站名(例:「Tony 管理系統」)。 */
  fullName: string
  logoUrl: string | null
  iconUrl: string | null
}

interface BrandingResponse {
  name_primary: string
  name_secondary: string
  logo_url: string | null
  icon_url: string | null
}

// 管理系統外觀(主/副站名 + logo + icon)。公開端點,登入前也能讀。url 是同網域相對路徑(/storage/... 由前端轉發給 dbap)。
export function useBranding(): Branding {
  const { data } = useQuery({
    queryKey: ['branding'],
    queryFn: async () => (await api.get<BrandingResponse>('/branding')).data,
    staleTime: 60_000,
  })

  const namePrimary = data?.name_primary ?? 'CRM'
  const nameSecondary = data?.name_secondary ?? ''

  return {
    namePrimary,
    nameSecondary,
    fullName: nameSecondary ? `${namePrimary} ${nameSecondary}` : namePrimary,
    logoUrl: data?.logo_url ? data.logo_url : null,
    iconUrl: data?.icon_url ? data.icon_url : null,
  }
}
