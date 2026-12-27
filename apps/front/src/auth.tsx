import { createContext, useCallback, useContext, useEffect, useState, type ReactNode } from 'react'
import { api, wasSignedIn } from '@/lib/api'

export interface Agent {
  id: number
  name: string
  email: string
  roles: string[]
  permissions: string[]
  must_change_credentials: boolean
  /** 已啟用兩步驟驗證。 */
  two_factor_enabled: boolean
  /** 角色被要求啟用 2FA(後端 AUTH_REQUIRE_2FA_ROLES);未啟用前後台只能進帳號設定。 */
  two_factor_required: boolean
  /** 公開展示帳號鎖定:禁止變更密碼與 2FA。 */
  account_locked?: boolean
}

/** 密碼對了但還差第二步驟時,login() 回這個而不是 Agent。 */
export interface TwoFactorChallenge {
  twoFactorRequired: true
}

// eslint-disable-next-line react-refresh/only-export-components
export function isTwoFactorChallenge(v: Agent | TwoFactorChallenge): v is TwoFactorChallenge {
  return 'twoFactorRequired' in v
}

interface AuthContextValue {
  agent: Agent | null
  loading: boolean
  login: (email: string, password: string) => Promise<Agent | TwoFactorChallenge>
  /** 送出 TOTP 或備援碼,完成登入。 */
  loginTwoFactor: (code: string) => Promise<Agent>
  logout: () => Promise<void>
  hasRole: (...roles: string[]) => boolean
  /** 是否擁有某操作權限(owner 一律 true)。 */
  can: (permission: string) => boolean
  /** 首次登入設定帳密完成後,套用新的 profile(session 由後端輪換)。 */
  applySession: (agent: Agent) => void
}

const AuthContext = createContext<AuthContextValue | null>(null)

export function AuthProvider({ children }: { children: ReactNode }) {
  const [agent, setAgent] = useState<Agent | null>(null)
  // 沒有提示 cookie 就不會發 /me,也就沒有要等的東西 → 直接不進 loading。
  const [loading, setLoading] = useState(() => wasSignedIn())

  // 憑證在 HttpOnly cookie 裡,JS 看不到 → 「是否已登入」只能問後端。
  // 沒登入時 /me 回 401,catch 掉當作未登入即可;連提示 cookie 都沒有就別白跑一趟。
  useEffect(() => {
    if (!wasSignedIn()) return
    api
      .get<{ agent: Agent }>('/me')
      .then((r) => setAgent(r.data.agent))
      .catch(() => setAgent(null))
      .finally(() => setLoading(false))
  }, [])

  const login = useCallback(async (email: string, password: string): Promise<Agent | TwoFactorChallenge> => {
    const r = await api.post<{ agent?: Agent; two_factor_required?: boolean }>('/login', { email, password })
    // 有 2FA 的帳號:這一步後端「還沒」建立登入狀態,所以這裡也不能設 agent。
    if (r.data.two_factor_required) return { twoFactorRequired: true }
    const agent = r.data.agent as Agent
    setAgent(agent)
    return agent
  }, [])

  const loginTwoFactor = useCallback(async (code: string): Promise<Agent> => {
    const r = await api.post<{ agent: Agent }>('/login/2fa', { code })
    setAgent(r.data.agent)
    return r.data.agent
  }, [])

  const logout = useCallback(async () => {
    try {
      await api.post('/logout')
    } catch {
      // 忽略:即使後端撤銷失敗,本地仍當作已登出。
    }
    setAgent(null)
  }, [])

  const hasRole = useCallback(
    (...roles: string[]) => !!agent && roles.some((r) => agent.roles.includes(r)),
    [agent],
  )

  const can = useCallback(
    (permission: string) =>
      !!agent && (agent.roles.includes('owner') || agent.permissions.includes(permission)),
    [agent],
  )

  const applySession = useCallback((next: Agent) => {
    setAgent(next)
  }, [])

  return (
    <AuthContext.Provider value={{ agent, loading, login, loginTwoFactor, logout, hasRole, can, applySession }}>
      {children}
    </AuthContext.Provider>
  )
}

// eslint-disable-next-line react-refresh/only-export-components
export function useAuth(): AuthContextValue {
  const ctx = useContext(AuthContext)
  if (!ctx) throw new Error('useAuth must be used within AuthProvider')
  return ctx
}
