import { useState } from 'react'
import { useMutation, useQueryClient } from '@tanstack/react-query'
import {
  Button,
  Checkbox,
  Chip,
  Input,
  Modal,
  ModalBody,
  ModalContent,
  ModalFooter,
  ModalHeader,
  Select,
  SelectItem,
  Snippet,
  Switch,
  Textarea,
} from '@heroui/react'
import { api, apiError } from '@/lib/api'
import { toastOk } from '@/lib/toast'
import { fmtMoney, fmtNum } from '@/lib/format'
import type { Feature, Member, Plan, Subscription } from '@/lib/types'

const FEATURE_UNITS: { key: Feature['unit']; label: string }[] = [
  { key: 'requests', label: 'requests (次數)' },
  { key: 'characters', label: 'characters (字數)' },
  { key: 'minutes', label: 'minutes (分鐘)' },
  { key: 'one_time', label: 'one_time (一次性)' },
]

const FEATURE_MODES: { key: Feature['mode']; label: string }[] = [
  { key: 'sync', label: 'sync (同步)' },
  { key: 'async', label: 'async (非同步佇列)' },
]

const FEATURE_STATUSES: Feature['status'][] = ['active', 'beta', 'disabled']

interface QuotaDraft {
  enabled: boolean
  included_quota: string
  overage_unit_price: string
  rate_limit_per_min: string
}

const emptyQuota = (): QuotaDraft => ({
  enabled: false,
  included_quota: '',
  overage_unit_price: '',
  rate_limit_per_min: '',
})

/* -------------------------------------------------------------------------- */
/* 1. 新增方案精靈：Step 1 方案基本 → Step 2 綁定功能配額 → Step 3(選填)建訂閱   */
/* -------------------------------------------------------------------------- */

export function PlanWizardModal({
  isOpen,
  onClose,
  features,
  members,
  canCreateSub,
  onCreated,
}: {
  isOpen: boolean
  onClose: () => void
  features: Feature[]
  members: Member[]
  canCreateSub: boolean
  onCreated: (planId: number) => void
}) {
  const qc = useQueryClient()
  const [step, setStep] = useState<1 | 2 | 3>(1)
  const [createdPlan, setCreatedPlan] = useState<Plan | null>(null)
  const [err, setErr] = useState('')

  // Step 1
  const [form, setForm] = useState({
    code: '',
    name: '',
    description: '',
    price_monthly: '',
    currency: 'TWD',
    is_public: true,
  })

  // Step 2: feature_id -> QuotaDraft
  const [quotas, setQuotas] = useState<Record<number, QuotaDraft>>({})

  // Step 3: optional subscription
  const [memberId, setMemberId] = useState('')

  const resetAndClose = () => {
    setStep(1)
    setCreatedPlan(null)
    setForm({ code: '', name: '', description: '', price_monthly: '', currency: 'TWD', is_public: true })
    setQuotas({})
    setMemberId('')
    setErr('')
    onClose()
  }

  const createPlan = useMutation({
    mutationFn: () =>
      api.post<Plan>('/plans', {
        ...form,
        code: form.code.trim(),
        name: form.name.trim(),
        description: form.description.trim() || null,
        price_monthly: Number(form.price_monthly),
        currency: form.currency.trim().toUpperCase(),
      }),
    onSuccess: (res) => {
      setErr('')
      setCreatedPlan(res.data)
      qc.invalidateQueries({ queryKey: ['plans'] })
      toastOk(`已建立方案「${res.data.name}」`, '接著設定此方案包含的功能與配額。')
      setStep(2)
    },
    onError: (e) => setErr(apiError(e, '建立方案失敗')),
  })

  const saveQuotas = useMutation({
    mutationFn: async () => {
      if (!createdPlan) return
      const selected = Object.entries(quotas).filter(([, v]) => v.enabled)
      for (const [fid, q] of selected) {
        await api.put(`/plans/${createdPlan.id}/quotas`, {
          feature_id: Number(fid),
          included_quota: q.included_quota === '' ? null : Number(q.included_quota),
          overage_unit_price: q.overage_unit_price === '' ? null : Number(q.overage_unit_price),
          overage_block_size: 1,
          overage_cap: null,
          rate_limit_per_min: q.rate_limit_per_min === '' ? null : Number(q.rate_limit_per_min),
        })
      }
    },
    onSuccess: () => {
      setErr('')
      qc.invalidateQueries({ queryKey: ['plans'] })
      qc.invalidateQueries({ queryKey: ['features'] })
      toastOk('已綁定方案功能配額')
      if (canCreateSub && members.length > 0) {
        setStep(3)
      } else if (createdPlan) {
        onCreated(createdPlan.id)
        resetAndClose()
      }
    },
    onError: (e) => setErr(apiError(e, '設定配額失敗')),
  })

  const createSub = useMutation({
    mutationFn: () =>
      api.post<Subscription>('/subscriptions', {
        member_id: Number(memberId),
        plan_id: createdPlan?.id,
        gateway: 'manual',
      }),
    onSuccess: () => {
      qc.invalidateQueries({ queryKey: ['subscriptions'] })
      qc.invalidateQueries({ queryKey: ['plans'] })
      toastOk('已為客戶建立訂閱')
      if (createdPlan) onCreated(createdPlan.id)
      resetAndClose()
    },
    onError: (e) => setErr(apiError(e, '建立訂閱失敗')),
  })

  const updateQuota = (fid: number, patch: Partial<QuotaDraft>) => {
    setQuotas((prev) => ({ ...prev, [fid]: { ...(prev[fid] ?? emptyQuota()), ...patch } }))
  }

  return (
    <Modal id="relation-plan-wizard-modal" isOpen={isOpen} onClose={resetAndClose} size="2xl" placement="center" scrollBehavior="inside">
      <ModalContent id="relation-plan-wizard-content">
        <ModalHeader id="relation-plan-wizard-header" className="flex items-center justify-between font-display">
          <span>新增方案精靈</span>
          <Chip id="relation-plan-wizard-step-chip" size="sm" variant="flat" color="primary">
            步驟 {step} / {canCreateSub && members.length > 0 ? 3 : 2}
          </Chip>
        </ModalHeader>
        <ModalBody id="relation-plan-wizard-body" className="gap-3">
          {step === 1 && (
            <div id="relation-plan-wizard-step1" className="space-y-3">
              <p className="text-xs text-content-muted">步驟 1：填寫方案基本資訊與定價，下一步將設定此方案包含的功能與配額。</p>
              <div className="grid grid-cols-2 gap-3">
                <Input
                  id="relation-plan-wiz-code"
                  label="Code"
                  placeholder="例如 starter、pro"
                  variant="bordered"
                  value={form.code}
                  onValueChange={(v) => setForm({ ...form, code: v })}
                />
                <Input
                  id="relation-plan-wiz-name"
                  label="名稱"
                  placeholder="例如 專業版"
                  variant="bordered"
                  value={form.name}
                  onValueChange={(v) => setForm({ ...form, name: v })}
                />
              </div>
              <Textarea
                id="relation-plan-wiz-desc"
                label="服務說明(選填)"
                variant="bordered"
                minRows={2}
                value={form.description}
                onValueChange={(v) => setForm({ ...form, description: v })}
              />
              <div className="grid grid-cols-2 gap-3">
                <Input
                  id="relation-plan-wiz-price"
                  label="月費"
                  type="number"
                  variant="bordered"
                  value={form.price_monthly}
                  onValueChange={(v) => setForm({ ...form, price_monthly: v })}
                />
                <Input
                  id="relation-plan-wiz-currency"
                  label="幣別"
                  variant="bordered"
                  value={form.currency}
                  onValueChange={(v) => setForm({ ...form, currency: v })}
                />
              </div>
              <Switch
                id="relation-plan-wiz-public"
                size="sm"
                isSelected={form.is_public}
                onValueChange={(v) => setForm({ ...form, is_public: v })}
              >
                <span className="text-sm text-content">開放會員在自助端訂閱此方案</span>
              </Switch>
            </div>
          )}

          {step === 2 && createdPlan && (
            <div id="relation-plan-wizard-step2" className="space-y-3">
              <p className="text-xs text-content-muted">
                步驟 2：勾選「<strong>{createdPlan.name}</strong>」要包含的功能模組並設定額度（留空代表無限制或硬上限）。
              </p>
              {features.length === 0 ? (
                <p className="rounded-md border border-border-soft p-3 text-sm text-content-faint">尚無可綁定的功能，請先新增功能。</p>
              ) : (
                <div id="relation-plan-wiz-features-list" className="space-y-2">
                  {features.map((f) => {
                    const q = quotas[f.id] ?? emptyQuota()
                    return (
                      <div
                        key={f.id}
                        id={`relation-plan-wiz-feature-row-${f.id}`}
                        className="rounded-md border border-border-soft p-3"
                      >
                        <Checkbox
                          id={`relation-plan-wiz-feature-check-${f.id}`}
                          isSelected={q.enabled}
                          onValueChange={(v) => updateQuota(f.id, { enabled: v })}
                        >
                          <span className="font-mono text-sm text-accent">{f.code}</span>
                          <span className="ml-2 text-sm text-content">{f.name}</span>
                          <span className="ml-2 font-mono text-xs text-content-faint">({f.unit})</span>
                        </Checkbox>
                        {q.enabled && (
                          <div className="mt-2 grid grid-cols-3 gap-2 pl-6">
                            <Input
                              id={`relation-plan-wiz-quota-inc-${f.id}`}
                              label="內含額度(空=∞)"
                              size="sm"
                              type="number"
                              variant="bordered"
                              value={q.included_quota}
                              onValueChange={(v) => updateQuota(f.id, { included_quota: v })}
                            />
                            <Input
                              id={`relation-plan-wiz-quota-over-${f.id}`}
                              label="超量單價(空=硬上限)"
                              size="sm"
                              type="number"
                              variant="bordered"
                              value={q.overage_unit_price}
                              onValueChange={(v) => updateQuota(f.id, { overage_unit_price: v })}
                            />
                            <Input
                              id={`relation-plan-wiz-quota-rl-${f.id}`}
                              label="RL/min(空=無)"
                              size="sm"
                              type="number"
                              variant="bordered"
                              value={q.rate_limit_per_min}
                              onValueChange={(v) => updateQuota(f.id, { rate_limit_per_min: v })}
                            />
                          </div>
                        )}
                      </div>
                    )
                  })}
                </div>
              )}
            </div>
          )}

          {step === 3 && createdPlan && (
            <div id="relation-plan-wizard-step3" className="space-y-3">
              <p className="text-xs text-content-muted">
                步驟 3（選填）：若現在就要將「<strong>{createdPlan.name}</strong>」指派給某位客戶，可直接建立訂閱；否則點「略過完成」。
              </p>
              <Select
                id="relation-plan-wiz-member-select"
                label="選擇客戶(選填)"
                variant="bordered"
                selectedKeys={memberId ? [memberId] : []}
                onChange={(e) => setMemberId(e.target.value)}
              >
                {members.map((m) => (
                  <SelectItem key={String(m.id)}>{`${m.name} (${m.email})`}</SelectItem>
                ))}
              </Select>
            </div>
          )}

          {err && (
            <p id="relation-plan-wizard-error" className="text-sm text-danger">
              {err}
            </p>
          )}
        </ModalBody>
        <ModalFooter id="relation-plan-wizard-footer">
          {step === 1 && (
            <>
              <Button id="relation-plan-wiz-cancel" variant="flat" onPress={resetAndClose}>
                取消
              </Button>
              <Button
                id="relation-plan-wiz-next1"
                color="primary"
                isDisabled={!form.code.trim() || !form.name.trim() || form.price_monthly === ''}
                isLoading={createPlan.isPending}
                onPress={() => createPlan.mutate()}
              >
                建立並設定功能配額
              </Button>
            </>
          )}
          {step === 2 && (
            <>
              <Button
                id="relation-plan-wiz-skip2"
                variant="flat"
                onPress={() => {
                  if (createdPlan) onCreated(createdPlan.id)
                  resetAndClose()
                }}
              >
                略過完成
              </Button>
              <Button
                id="relation-plan-wiz-next2"
                color="primary"
                isLoading={saveQuotas.isPending}
                onPress={() => saveQuotas.mutate()}
              >
                儲存配額並繼續
              </Button>
            </>
          )}
          {step === 3 && (
            <>
              <Button
                id="relation-plan-wiz-skip3"
                variant="flat"
                onPress={() => {
                  if (createdPlan) onCreated(createdPlan.id)
                  resetAndClose()
                }}
              >
                略過完成
              </Button>
              <Button
                id="relation-plan-wiz-finish"
                color="primary"
                isDisabled={!memberId}
                isLoading={createSub.isPending}
                onPress={() => createSub.mutate()}
              >
                建立訂閱並完成
              </Button>
            </>
          )}
        </ModalFooter>
      </ModalContent>
    </Modal>
  )
}

/* -------------------------------------------------------------------------- */
/* 2. 新增功能精靈：Step 1 建立功能 → Step 2(選填)掛入現有方案與配額           */
/* -------------------------------------------------------------------------- */

export function FeatureWizardModal({
  isOpen,
  onClose,
  plans,
  canManagePlans,
  onCreated,
}: {
  isOpen: boolean
  onClose: () => void
  plans: Plan[]
  canManagePlans: boolean
  onCreated: (featureId: number) => void
}) {
  const qc = useQueryClient()
  const [step, setStep] = useState<1 | 2>(1)
  const [createdFeature, setCreatedFeature] = useState<Feature | null>(null)
  const [err, setErr] = useState('')
  const [form, setForm] = useState<{
    code: string
    name: string
    unit: Feature['unit']
    mode: Feature['mode']
    status: Feature['status']
    description: string
  }>({
    code: '',
    name: '',
    unit: 'requests',
    mode: 'sync',
    status: 'active',
    description: '',
  })
  const [planQuotas, setPlanQuotas] = useState<Record<number, QuotaDraft>>({})

  const resetAndClose = () => {
    setStep(1)
    setCreatedFeature(null)
    setForm({ code: '', name: '', unit: 'requests', mode: 'sync', status: 'active', description: '' })
    setPlanQuotas({})
    setErr('')
    onClose()
  }

  const createFeature = useMutation({
    mutationFn: () =>
      api.post<Feature>('/features', {
        ...form,
        code: form.code.trim().toLowerCase(),
        name: form.name.trim(),
        description: form.description.trim() || null,
      }),
    onSuccess: (res) => {
      setErr('')
      setCreatedFeature(res.data)
      qc.invalidateQueries({ queryKey: ['features'] })
      toastOk(`已建立功能「${res.data.name}」`)
      if (canManagePlans && plans.length > 0) {
        setStep(2)
      } else {
        onCreated(res.data.id)
        resetAndClose()
      }
    },
    onError: (e) => setErr(apiError(e, '建立功能失敗')),
  })

  const bindPlans = useMutation({
    mutationFn: async () => {
      if (!createdFeature) return
      const selected = Object.entries(planQuotas).filter(([, v]) => v.enabled)
      for (const [pid, q] of selected) {
        await api.put(`/plans/${pid}/quotas`, {
          feature_id: createdFeature.id,
          included_quota: q.included_quota === '' ? null : Number(q.included_quota),
          overage_unit_price: q.overage_unit_price === '' ? null : Number(q.overage_unit_price),
          overage_block_size: 1,
          overage_cap: null,
          rate_limit_per_min: q.rate_limit_per_min === '' ? null : Number(q.rate_limit_per_min),
        })
      }
    },
    onSuccess: () => {
      qc.invalidateQueries({ queryKey: ['plans'] })
      qc.invalidateQueries({ queryKey: ['features'] })
      toastOk('已將功能關聯至所選方案')
      if (createdFeature) onCreated(createdFeature.id)
      resetAndClose()
    },
    onError: (e) => setErr(apiError(e, '綁定方案失敗')),
  })

  const updatePlanQuota = (pid: number, patch: Partial<QuotaDraft>) => {
    setPlanQuotas((prev) => ({ ...prev, [pid]: { ...(prev[pid] ?? emptyQuota()), ...patch } }))
  }

  return (
    <Modal id="relation-feature-wizard-modal" isOpen={isOpen} onClose={resetAndClose} size="2xl" placement="center" scrollBehavior="inside">
      <ModalContent id="relation-feature-wizard-content">
        <ModalHeader id="relation-feature-wizard-header" className="flex items-center justify-between font-display">
          <span>新增功能精靈</span>
          <Chip id="relation-feature-wizard-step-chip" size="sm" variant="flat" color="primary">
            步驟 {step} / {canManagePlans && plans.length > 0 ? 2 : 1}
          </Chip>
        </ModalHeader>
        <ModalBody id="relation-feature-wizard-body" className="gap-3">
          {step === 1 && (
            <div id="relation-feature-wizard-step1" className="space-y-3">
              <div className="grid grid-cols-2 gap-3">
                <Input
                  id="relation-feat-wiz-code"
                  label="服務代碼 (Code)"
                  placeholder="例如 ai_translate"
                  variant="bordered"
                  value={form.code}
                  onValueChange={(v) => setForm({ ...form, code: v })}
                />
                <Input
                  id="relation-feat-wiz-name"
                  label="服務名稱"
                  placeholder="例如 AI 多語翻譯"
                  variant="bordered"
                  value={form.name}
                  onValueChange={(v) => setForm({ ...form, name: v })}
                />
              </div>
              <div className="grid grid-cols-3 gap-3">
                <Select
                  id="relation-feat-wiz-unit"
                  label="計量單位"
                  variant="bordered"
                  selectedKeys={[form.unit]}
                  onChange={(e) => e.target.value && setForm({ ...form, unit: e.target.value as Feature['unit'] })}
                >
                  {FEATURE_UNITS.map((u) => (
                    <SelectItem key={u.key}>{u.label}</SelectItem>
                  ))}
                </Select>
                <Select
                  id="relation-feat-wiz-mode"
                  label="呼叫模式"
                  variant="bordered"
                  selectedKeys={[form.mode]}
                  onChange={(e) => e.target.value && setForm({ ...form, mode: e.target.value as Feature['mode'] })}
                >
                  {FEATURE_MODES.map((m) => (
                    <SelectItem key={m.key}>{m.label}</SelectItem>
                  ))}
                </Select>
                <Select
                  id="relation-feat-wiz-status"
                  label="狀態"
                  variant="bordered"
                  selectedKeys={[form.status]}
                  onChange={(e) => e.target.value && setForm({ ...form, status: e.target.value as Feature['status'] })}
                >
                  {FEATURE_STATUSES.map((s) => (
                    <SelectItem key={s}>{s}</SelectItem>
                  ))}
                </Select>
              </div>
              <Textarea
                id="relation-feat-wiz-desc"
                label="服務說明(選填)"
                variant="bordered"
                minRows={2}
                value={form.description}
                onValueChange={(v) => setForm({ ...form, description: v })}
              />
            </div>
          )}

          {step === 2 && createdFeature && (
            <div id="relation-feature-wizard-step2" className="space-y-3">
              <p className="text-xs text-content-muted">
                步驟 2：勾選要把「<strong className="font-mono">{createdFeature.code}</strong>」加入哪些現有方案並設定額度。
              </p>
              <div id="relation-feat-wiz-plans-list" className="space-y-2">
                {plans.filter((p) => p.status === 'active').map((p) => {
                  const q = planQuotas[p.id] ?? emptyQuota()
                  return (
                    <div key={p.id} id={`relation-feat-wiz-plan-row-${p.id}`} className="rounded-md border border-border-soft p-3">
                      <Checkbox
                        id={`relation-feat-wiz-plan-check-${p.id}`}
                        isSelected={q.enabled}
                        onValueChange={(v) => updatePlanQuota(p.id, { enabled: v })}
                      >
                        <span className="font-medium text-content">{p.name}</span>
                        <span className="ml-2 font-mono text-xs text-accent">{p.code}</span>
                        <span className="ml-2 font-mono text-xs text-content-faint">{fmtMoney(p.price_monthly, p.currency)}</span>
                      </Checkbox>
                      {q.enabled && (
                        <div className="mt-2 grid grid-cols-3 gap-2 pl-6">
                          <Input
                            id={`relation-feat-wiz-inc-${p.id}`}
                            label="內含額度(空=∞)"
                            size="sm"
                            type="number"
                            variant="bordered"
                            value={q.included_quota}
                            onValueChange={(v) => updatePlanQuota(p.id, { included_quota: v })}
                          />
                          <Input
                            id={`relation-feat-wiz-over-${p.id}`}
                            label="超量單價(空=硬上限)"
                            size="sm"
                            type="number"
                            variant="bordered"
                            value={q.overage_unit_price}
                            onValueChange={(v) => updatePlanQuota(p.id, { overage_unit_price: v })}
                          />
                          <Input
                            id={`relation-feat-wiz-rl-${p.id}`}
                            label="RL/min(空=無)"
                            size="sm"
                            type="number"
                            variant="bordered"
                            value={q.rate_limit_per_min}
                            onValueChange={(v) => updatePlanQuota(p.id, { rate_limit_per_min: v })}
                          />
                        </div>
                      )}
                    </div>
                  )
                })}
              </div>
            </div>
          )}

          {err && (
            <p id="relation-feature-wizard-error" className="text-sm text-danger">
              {err}
            </p>
          )}
        </ModalBody>
        <ModalFooter id="relation-feature-wizard-footer">
          {step === 1 ? (
            <>
              <Button id="relation-feat-wiz-cancel" variant="flat" onPress={resetAndClose}>
                取消
              </Button>
              <Button
                id="relation-feat-wiz-next1"
                color="primary"
                isDisabled={!form.code.trim() || !form.name.trim()}
                isLoading={createFeature.isPending}
                onPress={() => createFeature.mutate()}
              >
                {canManagePlans && plans.length > 0 ? '建立並指派方案' : '建立功能'}
              </Button>
            </>
          ) : (
            <>
              <Button
                id="relation-feat-wiz-skip2"
                variant="flat"
                onPress={() => {
                  if (createdFeature) onCreated(createdFeature.id)
                  resetAndClose()
                }}
              >
                略過完成
              </Button>
              <Button id="relation-feat-wiz-finish" color="primary" isLoading={bindPlans.isPending} onPress={() => bindPlans.mutate()}>
                儲存關聯並完成
              </Button>
            </>
          )}
        </ModalFooter>
      </ModalContent>
    </Modal>
  )
}

/* -------------------------------------------------------------------------- */
/* 3. 新增訂閱精靈：Step 1 選會員與方案(預覽功能) → Step 2(選填)發 API Key     */
/* -------------------------------------------------------------------------- */

export function SubscriptionWizardModal({
  isOpen,
  onClose,
  defaultPlanId,
  plans,
  members,
  canIssueKey,
  onCreated,
}: {
  isOpen: boolean
  onClose: () => void
  defaultPlanId: number | null
  plans: Plan[]
  members: Member[]
  canIssueKey: boolean
  onCreated: (subId: number) => void
}) {
  const qc = useQueryClient()
  const [step, setStep] = useState<1 | 2 | 3>(1)
  const [memberId, setMemberId] = useState('')
  const [planId, setPlanId] = useState(defaultPlanId ? String(defaultPlanId) : '')
  const [createdSub, setCreatedSub] = useState<Subscription | null>(null)
  const [keyName, setKeyName] = useState('default')
  const [expiresOn, setExpiresOn] = useState('')
  const [plaintext, setPlaintext] = useState<string | null>(null)
  const [err, setErr] = useState('')

  const activePlans = plans.filter((p) => p.status === 'active')
  const chosenPlan = activePlans.find((p) => String(p.id) === planId)

  const resetAndClose = () => {
    setStep(1)
    setMemberId('')
    setPlanId(defaultPlanId ? String(defaultPlanId) : '')
    setCreatedSub(null)
    setKeyName('default')
    setExpiresOn('')
    setPlaintext(null)
    setErr('')
    onClose()
  }

  const createSub = useMutation({
    mutationFn: () =>
      api.post<Subscription>('/subscriptions', {
        member_id: Number(memberId),
        plan_id: Number(planId),
        gateway: 'manual',
      }),
    onSuccess: (res) => {
      setErr('')
      setCreatedSub(res.data)
      qc.invalidateQueries({ queryKey: ['subscriptions'] })
      qc.invalidateQueries({ queryKey: ['plans'] })
      toastOk(`已建立訂閱 #${res.data.id}`)
      if (canIssueKey) {
        setStep(2)
      } else {
        onCreated(res.data.id)
        resetAndClose()
      }
    },
    onError: (e) => setErr(apiError(e, '建立訂閱失敗')),
  })

  const issueKey = useMutation({
    mutationFn: () =>
      api.post<{ plaintext: string }>(`/subscriptions/${createdSub?.id}/api-keys`, {
        name: keyName.trim(),
        expires_at: expiresOn ? new Date(`${expiresOn}T23:59:59`).toISOString() : undefined,
      }),
    onSuccess: (res) => {
      setErr('')
      setPlaintext(res.data.plaintext)
      qc.invalidateQueries({ queryKey: ['api-keys'] })
      toastOk('已核發 API Key')
      setStep(3)
    },
    onError: (e) => setErr(apiError(e, '發行金鑰失敗')),
  })

  return (
    <Modal id="relation-sub-wizard-modal" isOpen={isOpen} onClose={resetAndClose} size="lg" placement="center">
      <ModalContent id="relation-sub-wizard-content">
        <ModalHeader id="relation-sub-wizard-header" className="flex items-center justify-between font-display">
          <span>新增訂閱精靈</span>
          {step < 3 && (
            <Chip id="relation-sub-wizard-step-chip" size="sm" variant="flat" color="primary">
              步驟 {step} / {canIssueKey ? 2 : 1}
            </Chip>
          )}
        </ModalHeader>
        <ModalBody id="relation-sub-wizard-body" className="gap-3">
          {step === 1 && (
            <div id="relation-sub-wizard-step1" className="space-y-3">
              <Select
                id="relation-sub-wiz-member"
                label="客戶"
                variant="bordered"
                selectedKeys={memberId ? [memberId] : []}
                onChange={(e) => setMemberId(e.target.value)}
              >
                {members.map((m) => (
                  <SelectItem key={String(m.id)}>{`${m.name} (${m.email})`}</SelectItem>
                ))}
              </Select>
              <Select
                id="relation-sub-wiz-plan"
                label="方案"
                variant="bordered"
                selectedKeys={planId ? [planId] : []}
                onChange={(e) => setPlanId(e.target.value)}
              >
                {activePlans.map((p) => (
                  <SelectItem key={String(p.id)}>{`${p.name} (${p.code}) · ${fmtMoney(p.price_monthly, p.currency)}`}</SelectItem>
                ))}
              </Select>
              {chosenPlan && (
                <div id="relation-sub-wiz-plan-preview" className="rounded-md border border-border-soft bg-surface p-3 text-xs">
                  <div className="mb-1.5 font-semibold text-content">此方案包含的功能與配額：</div>
                  {chosenPlan.plan_feature_quotas?.length ? (
                    <div className="flex flex-wrap gap-1.5">
                      {chosenPlan.plan_feature_quotas.map((q) => (
                        <Chip key={q.id} size="sm" variant="flat">
                          {q.feature?.code ?? `#${q.feature_id}`} · {q.included_quota === null ? '∞' : fmtNum(q.included_quota)}
                        </Chip>
                      ))}
                    </div>
                  ) : (
                    <span className="text-content-faint">此方案尚未綁定任何功能。</span>
                  )}
                </div>
              )}
            </div>
          )}

          {step === 2 && createdSub && (
            <div id="relation-sub-wizard-step2" className="space-y-3">
              <p className="text-xs text-content-muted">
                步驟 2（選填）：為剛建立的訂閱 <span className="font-mono">#{createdSub.id}</span> 立即核發一把 API Key。
              </p>
              <Input
                id="relation-sub-wiz-key-name"
                label="金鑰名稱 / 標籤"
                variant="bordered"
                value={keyName}
                onValueChange={setKeyName}
              />
              <Input
                id="relation-sub-wiz-key-exp"
                type="date"
                label="到期日(選填,留空=不過期)"
                variant="bordered"
                value={expiresOn}
                onValueChange={setExpiresOn}
              />
            </div>
          )}

          {step === 3 && plaintext && (
            <div id="relation-sub-wizard-step3" className="space-y-3">
              <p className="text-sm text-content-muted">此金鑰明文只會顯示這一次，請立刻複製保存：</p>
              <Snippet id="relation-sub-wiz-key-snippet" symbol="" variant="bordered" className="w-full" classNames={{ pre: 'font-mono text-xs break-all whitespace-pre-wrap' }}>
                {plaintext}
              </Snippet>
            </div>
          )}

          {err && (
            <p id="relation-sub-wizard-error" className="text-sm text-danger">
              {err}
            </p>
          )}
        </ModalBody>
        <ModalFooter id="relation-sub-wizard-footer">
          {step === 1 && (
            <>
              <Button id="relation-sub-wiz-cancel" variant="flat" onPress={resetAndClose}>
                取消
              </Button>
              <Button
                id="relation-sub-wiz-next1"
                color="primary"
                isDisabled={!memberId || !planId}
                isLoading={createSub.isPending}
                onPress={() => createSub.mutate()}
              >
                {canIssueKey ? '建立並發行 API Key' : '建立訂閱'}
              </Button>
            </>
          )}
          {step === 2 && (
            <>
              <Button
                id="relation-sub-wiz-skip2"
                variant="flat"
                onPress={() => {
                  if (createdSub) onCreated(createdSub.id)
                  resetAndClose()
                }}
              >
                略過完成
              </Button>
              <Button
                id="relation-sub-wiz-issue"
                color="primary"
                isDisabled={!keyName.trim()}
                isLoading={issueKey.isPending}
                onPress={() => issueKey.mutate()}
              >
                核發金鑰
              </Button>
            </>
          )}
          {step === 3 && (
            <Button
              id="relation-sub-wiz-done"
              color="primary"
              onPress={() => {
                if (createdSub) onCreated(createdSub.id)
                resetAndClose()
              }}
            >
              我已保存並完成
            </Button>
          )}
        </ModalFooter>
      </ModalContent>
    </Modal>
  )
}

/* -------------------------------------------------------------------------- */
/* 4. 發行 API Key 精靈：自動帶入聚焦訂閱並預覽可呼叫功能                      */
/* -------------------------------------------------------------------------- */

export function ApiKeyWizardModal({
  isOpen,
  onClose,
  defaultSubId,
  subscriptions,
  plans,
  onCreated,
}: {
  isOpen: boolean
  onClose: () => void
  defaultSubId: number | null
  subscriptions: Subscription[]
  plans: Plan[]
  onCreated: () => void
}) {
  const qc = useQueryClient()
  const [subId, setSubId] = useState(defaultSubId ? String(defaultSubId) : '')
  const [name, setName] = useState('')
  const [expiresOn, setExpiresOn] = useState('')
  const [plaintext, setPlaintext] = useState<string | null>(null)
  const [err, setErr] = useState('')

  const chosenSub = subscriptions.find((s) => String(s.id) === subId)
  const chosenPlan = chosenSub ? plans.find((p) => p.id === chosenSub.plan_id) : undefined

  const resetAndClose = () => {
    setSubId(defaultSubId ? String(defaultSubId) : '')
    setName('')
    setExpiresOn('')
    setPlaintext(null)
    setErr('')
    onClose()
  }

  const issue = useMutation({
    mutationFn: () =>
      api.post<{ plaintext: string }>(`/subscriptions/${subId}/api-keys`, {
        name: name.trim(),
        expires_at: expiresOn ? new Date(`${expiresOn}T23:59:59`).toISOString() : undefined,
      }),
    onSuccess: (res) => {
      setErr('')
      setPlaintext(res.data.plaintext)
      qc.invalidateQueries({ queryKey: ['api-keys'] })
      toastOk('已發行 API Key')
      onCreated()
    },
    onError: (e) => setErr(apiError(e, '發行失敗')),
  })

  return (
    <Modal id="relation-key-wizard-modal" isOpen={isOpen} onClose={resetAndClose} size="lg" placement="center">
      <ModalContent id="relation-key-wizard-content">
        <ModalHeader id="relation-key-wizard-header" className="font-display">
          {plaintext ? '金鑰已發行（僅顯示一次）' : '發行 API Key'}
        </ModalHeader>
        <ModalBody id="relation-key-wizard-body" className="gap-3">
          {plaintext ? (
            <Snippet id="relation-key-wiz-snippet" symbol="" variant="bordered" className="w-full" classNames={{ pre: 'font-mono text-xs break-all whitespace-pre-wrap' }}>
              {plaintext}
            </Snippet>
          ) : (
            <>
              <Select
                id="relation-key-wiz-sub"
                label="歸屬訂閱"
                variant="bordered"
                selectedKeys={subId ? [subId] : []}
                onChange={(e) => setSubId(e.target.value)}
              >
                {subscriptions.map((s) => (
                  <SelectItem key={String(s.id)}>
                    {`#${s.id} · ${s.member?.name ?? `客戶 #${s.member_id}`} · ${s.plan?.name ?? `方案 #${s.plan_id}`}`}
                  </SelectItem>
                ))}
              </Select>
              {chosenPlan && (
                <div id="relation-key-wiz-plan-preview" className="rounded-md border border-border-soft bg-surface p-3 text-xs">
                  <div className="mb-1.5 font-semibold text-content">
                    此金鑰將繼承方案「{chosenPlan.name}」的功能權限：
                  </div>
                  {chosenPlan.plan_feature_quotas?.length ? (
                    <div className="flex flex-wrap gap-1.5">
                      {chosenPlan.plan_feature_quotas.map((q) => (
                        <Chip key={q.id} size="sm" variant="flat">
                          {q.feature?.code ?? `#${q.feature_id}`} · {q.included_quota === null ? '∞' : fmtNum(q.included_quota)}
                        </Chip>
                      ))}
                    </div>
                  ) : (
                    <span className="text-content-faint">此方案尚未綁定任何功能。</span>
                  )}
                </div>
              )}
              <Input id="relation-key-wiz-name" label="名稱 / 標籤" variant="bordered" value={name} onValueChange={setName} />
              <Input
                id="relation-key-wiz-exp"
                type="date"
                label="到期日(選填,留空=不過期)"
                variant="bordered"
                value={expiresOn}
                onValueChange={setExpiresOn}
              />
              {err && (
                <p id="relation-key-wiz-error" className="text-sm text-danger">
                  {err}
                </p>
              )}
            </>
          )}
        </ModalBody>
        <ModalFooter id="relation-key-wizard-footer">
          {plaintext ? (
            <Button id="relation-key-wiz-done" color="primary" onPress={resetAndClose}>
              我已保存
            </Button>
          ) : (
            <>
              <Button id="relation-key-wiz-cancel" variant="flat" onPress={resetAndClose}>
                取消
              </Button>
              <Button
                id="relation-key-wiz-submit"
                color="primary"
                isDisabled={!subId || !name.trim()}
                isLoading={issue.isPending}
                onPress={() => issue.mutate()}
              >
                發行金鑰
              </Button>
            </>
          )}
        </ModalFooter>
      </ModalContent>
    </Modal>
  )
}
