import { createContext, useCallback, useContext, useEffect, useState, type ReactNode } from 'react'
import { api, wasSignedIn } from '@/lib/api'

export interface Member {
  id: number
  name: string
  email: string
  company: string | null
  must_change_password: boolean
  google_linked: boolean
}

export interface RegisterResult {
  requires_verification: boolean
  email: string
  message: string
  sandbox_verification_code?: string
}

interface AuthContextValue {
  member: Member | null
  loading: boolean
  login: (email: string, password: string) => Promise<Member>
  register: (payload: { name: string; email: string; password: string; password_confirmation: string; company?: string }) => Promise<RegisterResult>
  verifyEmail: (email: string, code: string) => Promise<Member>
  resendVerification: (email: string) => Promise<{ ok: boolean; message: string; sandbox_verification_code?: string }>
  setPassword: (password: string, confirm: string) => Promise<Member>
  unlinkGoogle: () => Promise<void>
  logout: () => Promise<void>
}

const AuthContext = createContext<AuthContextValue | null>(null)

export function AuthProvider({ children }: { children: ReactNode }) {
  const [member, setMember] = useState<Member | null>(null)
  // 沒有提示 cookie 就不會發 /me,也就沒有要等的東西 → 直接不進 loading。
  const [loading, setLoading] = useState(() => wasSignedIn())

  // 憑證在 HttpOnly cookie 裡,JS 看不到 → 「是否已登入」只能問後端。
  // 連提示 cookie 都沒有就別白跑一趟註定 401 的請求。
  useEffect(() => {
    if (!wasSignedIn()) return
    api
      .get<{ member: Member }>('/me')
      .then((r) => setMember(r.data.member))
      .catch(() => setMember(null))
      .finally(() => setLoading(false))
  }, [])

  const login = useCallback(async (email: string, password: string): Promise<Member> => {
    const r = await api.post<{ member: Member }>('/login', { email, password })
    setMember(r.data.member)
    return r.data.member
  }, [])

  const register = useCallback(
    async (payload: { name: string; email: string; password: string; password_confirmation: string; company?: string }): Promise<RegisterResult> => {
      const r = await api.post<RegisterResult>('/register', payload)
      return r.data
    },
    [],
  )

  const verifyEmail = useCallback(async (email: string, code: string): Promise<Member> => {
    const r = await api.post<{ member: Member }>('/verify-email', { email, code })
    setMember(r.data.member)
    return r.data.member
  }, [])

  const resendVerification = useCallback(async (email: string) => {
    const r = await api.post<{ ok: boolean; message: string; sandbox_verification_code?: string }>('/resend-verification', { email })
    return r.data
  }, [])

  const setPassword = useCallback(async (password: string, confirm: string): Promise<Member> => {
    const r = await api.put<{ member: Member }>('/account/password', {
      password,
      password_confirmation: confirm,
    })
    setMember(r.data.member)
    return r.data.member
  }, [])

  const unlinkGoogle = useCallback(async () => {
    await api.delete('/account/broker')
    setMember((m) => (m ? { ...m, google_linked: false } : m))
  }, [])

  const logout = useCallback(async () => {
    try {
      await api.post('/logout')
    } catch {
      // 忽略:即使後端撤銷失敗,本地仍當作已登出。
    }
    setMember(null)
  }, [])

  return (
    <AuthContext.Provider value={{ member, loading, login, register, verifyEmail, resendVerification, setPassword, unlinkGoogle, logout }}>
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
