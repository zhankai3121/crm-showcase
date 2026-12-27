import { useRef, useState, type RefObject } from 'react'
import { Navigate } from 'react-router-dom'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Button, Input, Select, SelectItem, Switch, Tab, Tabs } from '@heroui/react'
import { api, apiError } from '@/lib/api'
import { toastApiError, toastOk } from '@/lib/toast'
import { useAuth, type Agent } from '@/auth'
import type { ServiceKey, SystemSettings } from '@/lib/types'
import { PageHeader } from '@/components/ui/PageHeader'
import { QueryState } from '@/components/ui/QueryState'

const SERVICES: { key: ServiceKey; label: string }[] = [
  { key: 'dbap', label: 'dbap' },
  { key: 'api', label: 'api' },
  { key: 'front-admin', label: 'front-admin' },
  { key: 'front-member', label: 'front-member' },
]

// 系統頁僅 owner 可用(設定皆 owner-only)。功能用 tabs 切換。
export default function System() {
  const { hasRole } = useAuth()
  if (!hasRole('owner')) return <Navigate to="/" replace />

  return (
    <div>
      <PageHeader title="系統" subtitle="平台維運設定(owner)" />
      <Tabs id="system-tabs" aria-label="系統功能" variant="underlined" classNames={{ tabList: 'mb-2' }}>
        <Tab id="system-tab-appearance" key="appearance" title="外觀設定">
          <AppearanceTab />
        </Tab>
        <Tab id="system-tab-security" key="security" title="安全設定">
          <SecuritySettings />
        </Tab>
        <Tab id="system-tab-webhook" key="webhook" title="報錯 Webhook">
          <WebhookSettings />
        </Tab>
      </Tabs>
    </div>
  )
}

/* ------------------------------- 外觀設定 ------------------------------- */

type Scope = 'admin' | 'member'

interface Appearance {
  name_primary: string
  name_secondary: string
  logo_url: string | null
  icon_url: string | null
}

function AppearanceTab() {
  const { data, isLoading, error } = useQuery({
    queryKey: ['system', 'appearance'],
    queryFn: async () => (await api.get<Record<Scope, Appearance>>('/system/appearance')).data,
  })

  return (
    <QueryState isLoading={isLoading} error={error}>
      {data && (
        <Tabs aria-label="外觀範圍" variant="solid" classNames={{ tabList: 'mb-3' }}>
          <Tab key="admin" title="管理系統外觀">
            <AppearanceEditor
              scope="admin"
              title="管理系統外觀"
              hint="顯示在管理後台側欄、登入頁與瀏覽器標題;Icon 當作 favicon(未上傳則用 Logo)。"
              value={data.admin}
            />
          </Tab>
          <Tab key="member" title="會員系統外觀">
            <AppearanceEditor
              scope="member"
              title="會員系統外觀"
              hint="顯示在會員自助前端的登入頁與瀏覽器標題;Icon 當作 favicon(未上傳則用 Logo)。"
              value={data.member}
            />
          </Tab>
        </Tabs>
      )}
    </QueryState>
  )
}

// state 從 props 初始化一次即可:這個編輯器要等 query 有資料才會掛載,
// 用 effect 把 props 同步回 state 只會在背景重抓時蓋掉使用者正在打的字。
function AppearanceEditor({ scope, title, hint, value }: { scope: Scope; title: string; hint: string; value: Appearance }) {
  const qc = useQueryClient()
  const [primary, setPrimary] = useState(value.name_primary)
  const [secondary, setSecondary] = useState(value.name_secondary)
  const [msg, setMsg] = useState<{ kind: 'ok' | 'err'; text: string } | null>(null)
  const logoRef = useRef<HTMLInputElement>(null)
  const iconRef = useRef<HTMLInputElement>(null)

  // 編輯 admin 範圍時順手更新管理後台自身的 chrome(側欄/標題)。
  const refresh = () => {
    qc.invalidateQueries({ queryKey: ['system', 'appearance'] })
    if (scope === 'admin') qc.invalidateQueries({ queryKey: ['branding'] })
  }

  const saveNames = useMutation({
    mutationFn: () => api.put('/system/appearance', { scope, name_primary: primary, name_secondary: secondary }),
    onSuccess: () => {
      setMsg({ kind: 'ok', text: '已儲存站名' })
      refresh()
    },
    onError: (e) => setMsg({ kind: 'err', text: apiError(e, '儲存失敗') }),
  })

  const upload = useMutation({
    mutationFn: ({ kind, file }: { kind: 'logo' | 'icon'; file: File }) => {
      const fd = new FormData()
      fd.append('scope', scope)
      fd.append('kind', kind)
      fd.append('image', file)
      return api.post('/system/appearance/image', fd)
    },
    onSuccess: (_r, v) => {
      setMsg({ kind: 'ok', text: `${v.kind === 'logo' ? 'Logo' : 'Icon'} 已更新` })
      refresh()
    },
    onError: (e) => setMsg({ kind: 'err', text: apiError(e, '上傳失敗(限圖片,≤2MB)') }),
  })

  const remove = useMutation({
    mutationFn: (kind: 'logo' | 'icon') => api.delete('/system/appearance/image', { data: { scope, kind } }),
    onSuccess: (_r, kind) => {
      setMsg({ kind: 'ok', text: `${kind === 'logo' ? 'Logo' : 'Icon'} 已移除` })
      refresh()
    },
    onError: (e) => setMsg({ kind: 'err', text: apiError(e, '移除失敗') }),
  })

  const fullName = secondary ? `${primary} ${secondary}` : primary || 'CRM'
  const logoSrc = value.logo_url
  const iconSrc = value.icon_url

  return (
    <section className="rounded-lg border border-border bg-bg-elevated/40 p-5">
      <div className="mb-1 font-display text-base font-semibold text-content">{title}</div>
      <p className="mb-4 text-sm text-content-muted">{hint}</p>

      <div className="grid max-w-xl gap-4">
        <div className="grid gap-3 sm:grid-cols-2">
          <Input label="主站名" variant="bordered" value={primary} onValueChange={setPrimary} />
          <Input label="副站名(選填)" variant="bordered" value={secondary} onValueChange={setSecondary} />
        </div>

        {/* 預覽 */}
        <div className="rounded-md border border-border-soft bg-surface px-4 py-3">
          <div className="mb-1 text-xs text-content-faint">預覽(瀏覽器標題 / 站名)</div>
          <div className="flex items-center gap-2">
            {iconSrc ? (
              <img src={iconSrc} alt="icon" className="h-6 w-6 rounded object-contain" />
            ) : (
              <div className="h-6 w-6 rounded bg-accent" />
            )}
            <span className="font-display text-base font-bold text-content">
              {primary || 'CRM'}
              {secondary && <span className="ml-1 font-normal text-content-muted">{secondary}</span>}
            </span>
          </div>
          <div className="mt-1 font-mono text-xs text-content-faint">title: {fullName}</div>
        </div>

        <div>
          <Button color="primary" isLoading={saveNames.isPending} isDisabled={!primary} onPress={() => saveNames.mutate()}>
            儲存站名
          </Button>
        </div>

        <div className="grid gap-4 sm:grid-cols-2">
          <ImageSlot
            label="Logo"
            src={logoSrc}
            inputRef={logoRef}
            uploading={upload.isPending}
            removing={remove.isPending}
            onPick={(file) => upload.mutate({ kind: 'logo', file })}
            onRemove={() => remove.mutate('logo')}
          />
          <ImageSlot
            label="Icon(未上傳則同 Logo)"
            src={iconSrc}
            inputRef={iconRef}
            uploading={upload.isPending}
            removing={remove.isPending}
            canRemove={!!value.icon_url}
            onPick={(file) => upload.mutate({ kind: 'icon', file })}
            onRemove={() => remove.mutate('icon')}
          />
        </div>

        {msg && <p className={`text-sm ${msg.kind === 'ok' ? 'text-success' : 'text-danger'}`}>{msg.text}</p>}
      </div>
    </section>
  )
}

function ImageSlot({
  label,
  src,
  inputRef,
  uploading,
  removing,
  canRemove = true,
  onPick,
  onRemove,
}: {
  label: string
  src: string | null
  inputRef: RefObject<HTMLInputElement | null>
  uploading: boolean
  removing: boolean
  canRemove?: boolean
  onPick: (file: File) => void
  onRemove: () => void
}) {
  return (
    <div>
      <div className="mb-2 text-sm text-content-muted">{label}</div>
      <div className="flex items-center gap-3">
        {src ? (
          <img src={src} alt={label} className="h-14 w-14 rounded-lg border border-border-soft object-contain" />
        ) : (
          <div className="grid h-14 w-14 place-items-center rounded-lg border border-dashed border-border-soft text-xs text-content-faint">
            無
          </div>
        )}
        <input
          ref={inputRef}
          type="file"
          accept="image/png,image/jpeg,image/svg+xml,image/webp,image/x-icon"
          className="hidden"
          onChange={(e) => {
            const f = e.target.files?.[0]
            if (f) onPick(f)
            e.target.value = ''
          }}
        />
        <div className="flex flex-col gap-1">
          <Button size="sm" variant="flat" isLoading={uploading} onPress={() => inputRef.current?.click()}>
            上傳
          </Button>
          {src && canRemove && (
            <Button size="sm" variant="light" color="danger" isLoading={removing} onPress={onRemove}>
              移除
            </Button>
          )}
        </div>
      </div>
    </div>
  )
}

/* ------------------------------- 安全設定 ------------------------------- */

function SecuritySettings() {
  const { data, isLoading, error } = useQuery({
    queryKey: ['system', 'settings'],
    queryFn: async () => (await api.get<SystemSettings>('/system/settings')).data,
  })

  return (
    <section id="system-security-section" className="rounded-lg border border-border bg-bg-elevated/40 p-5">
      <div id="system-security-title" className="mb-1 font-display text-base font-semibold text-content">
        後台管理登入兩步驟驗證（2FA）
      </div>
      <p id="system-security-desc" className="mb-4 text-sm text-content-muted">
        全站統一控制所有後台管理員（含主管理員與子管理員）的登入兩步驟驗證。
      </p>

      <QueryState isLoading={isLoading} error={error}>
        {data && <SecurityEditor enabled={data.admin_2fa_enabled} />}
      </QueryState>
    </section>
  )
}

function SecurityEditor({ enabled }: { enabled: boolean }) {
  const qc = useQueryClient()
  const { applySession } = useAuth()

  const toggle = useMutation({
    mutationFn: (next: boolean) => api.put<SystemSettings>('/system/settings', { admin_2fa_enabled: next }),
    onSuccess: (res) => {
      const isOn = res.data.admin_2fa_enabled
      toastOk(
        isOn ? '已啟用全站後台 2FA' : '已關閉全站後台 2FA',
        isOn
          ? '已綁定兩步驟驗證的管理員登入時須輸入驗證碼。'
          : '所有後台管理員登入將跳過 2FA 驗證，既有的驗證器綁定資料會保留。',
      )
      qc.invalidateQueries({ queryKey: ['system', 'settings'] })
      qc.invalidateQueries({ queryKey: ['2fa'] })
      // 同步更新目前登入者 profile：若 owner 尚未綁定且剛開啟全站 2FA，會平滑導向「設定 → 帳號安全」。
      api
        .get<{ agent: Agent }>('/me')
        .then((r) => applySession(r.data.agent))
        .catch(() => {})
    },
    onError: (e) => toastApiError('更新安全設定失敗', e),
  })

  return (
    <div id="system-security-editor" className="max-w-xl space-y-3">
      <div
        id="system-security-2fa-row"
        className="flex items-center justify-between gap-4 rounded-md border border-border-soft px-4 py-3"
      >
        <div id="system-security-2fa-info">
          <div id="system-security-2fa-label" className="text-sm font-medium text-content">
            啟用全站兩步驟驗證
          </div>
          <p id="system-security-2fa-hint" className="mt-0.5 text-xs text-content-muted">
            {enabled
              ? '目前為開啟狀態：已綁定 2FA 的管理員登入時須輸入驗證碼（未綁定者不影響後台操作，可至「設定 → 帳號安全」自行綁定）。'
              : '目前為關閉狀態：所有後台管理員登入皆跳過 2FA（既有綁定資料保留，重新啟用免重綁）。'}
          </p>
        </div>
        <Switch
          id="system-security-2fa-switch"
          aria-label="啟用全站兩步驟驗證"
          isSelected={enabled}
          isDisabled={toggle.isPending}
          onValueChange={(v) => toggle.mutate(v)}
        />
      </div>
    </div>
  )
}

/* ----------------------------- 報錯 webhook 設定 ----------------------------- */

function WebhookSettings() {
  const { data, isLoading, error } = useQuery({
    queryKey: ['system', 'settings'],
    queryFn: async () => (await api.get<SystemSettings>('/system/settings')).data,
  })

  return (
    <section className="rounded-lg border border-border bg-bg-elevated/40 p-5">
      <div className="mb-1 font-display text-base font-semibold text-content">Discord 報錯 webhook</div>
      <p className="mb-4 text-sm text-content-muted">
        錯誤發生時推到 Discord。dbap / api / front-admin / front-member 各自開關;訊息標注來源、等級與系統時間。
        非同步送出(不阻塞請求)、同錯 30 秒內節流、撞 Discord 限流自動退避。
      </p>

      <QueryState isLoading={isLoading} error={error}>
        {data && <WebhookEditor value={data} />}
      </QueryState>
    </section>
  )
}

// 表單 state 由 props 初始化一次(等 query 有資料才掛載),不用 effect 反覆同步——
// 那會在背景重抓時把使用者正在輸入的內容蓋掉。
function WebhookEditor({ value }: { value: SystemSettings }) {
  const qc = useQueryClient()
  const [url, setUrl] = useState(value.discord_webhook_url)
  const [toggles, setToggles] = useState<Record<ServiceKey, boolean>>(value.report_enabled)
  const [minLevel, setMinLevel] = useState(value.report_min_level)

  const save = useMutation({
    mutationFn: () =>
      api.put('/system/settings', { discord_webhook_url: url || null, report_min_level: minLevel, report_enabled: toggles }),
    onSuccess: () => {
      const on = SERVICES.filter((s) => toggles[s.key]).map((s) => s.label)
      toastOk('已儲存報錯設定', on.length ? `目前開啟回報的服務:${on.join('、')}(最低等級 ${minLevel})` : '所有服務的 Discord 回報都是關閉的。')
      qc.invalidateQueries({ queryKey: ['system', 'settings'] })
    },
    onError: (e) => toastApiError('儲存失敗', e),
  })

  const test = useMutation({
    mutationFn: () => api.post('/system/webhook/test', { discord_webhook_url: url || null }),
    onSuccess: () => toastOk('測試訊息已送出', '去 Discord 頻道看看有沒有收到。'),
    onError: (e) => toastApiError('測試失敗(webhook 無效?)', e),
  })

  return (
    <div className="space-y-4">
      <Input
        label="Webhook URL"
        variant="bordered"
        placeholder="https://discord.com/api/webhooks/…"
        value={url}
        onValueChange={setUrl}
        classNames={{ input: 'font-mono text-xs' }}
      />

      <Select
        label="最低回報等級"
        variant="bordered"
        className="max-w-xs"
        description="低於此等級的錯誤不送 Discord"
        selectedKeys={[minLevel]}
        onChange={(e) => e.target.value && setMinLevel(e.target.value)}
      >
        {(value.levels ?? ['error']).map((lv) => (
          <SelectItem key={lv}>{lv}</SelectItem>
        ))}
      </Select>

      <div className="grid grid-cols-1 gap-2 sm:grid-cols-2">
        {SERVICES.map((s) => (
          <div key={s.key} className="flex items-center justify-between rounded-md border border-border-soft px-3 py-2">
            <span className="font-mono text-sm text-content">{s.label}</span>
            <Switch size="sm" isSelected={toggles[s.key]} onValueChange={(v) => setToggles((t) => ({ ...t, [s.key]: v }))} />
          </div>
        ))}
      </div>

      <div className="font-mono text-xs text-content-faint">
        伺服器時間 {value.server_time} ({value.timezone})
      </div>

      <div className="flex gap-3">
        <Button color="primary" isLoading={save.isPending} onPress={() => save.mutate()}>
          儲存設定
        </Button>
        <Button variant="flat" isDisabled={!url} isLoading={test.isPending} onPress={() => test.mutate()}>
          送測試訊息
        </Button>
      </div>
    </div>
  )
}
