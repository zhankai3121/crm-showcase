import { useState } from 'react'
import { useMutation, useQueryClient } from '@tanstack/react-query'
import {
  Button,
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
import { toastApiError, toastOk } from '@/lib/toast'
import { fmtNum } from '@/lib/format'
import { useConfirm } from '@/components/ui/ConfirmDialog'
import type { ApiKey, Feature, Plan, Subscription } from '@/lib/types'

export type EditTarget =
  | { kind: 'feature'; item: Feature }
  | { kind: 'plan'; item: Plan }
  | { kind: 'subscription'; item: Subscription }
  | { kind: 'apikey'; item: ApiKey }

export function RelationEditorModal({
  target,
  plans,
  features,
  onClose,
}: {
  target: EditTarget | null
  plans: Plan[]
  features: Feature[]
  onClose: () => void
}) {
  if (!target) return null
  if (target.kind === 'feature') return <EditFeatureModal feature={target.item} onClose={onClose} />
  if (target.kind === 'plan') return <EditPlanAndQuotasModal plan={target.item} features={features} onClose={onClose} />
  if (target.kind === 'subscription') return <EditSubscriptionModal sub={target.item} plans={plans} onClose={onClose} />
  return <EditApiKeyModal apiKey={target.item} onClose={onClose} />
}

/* ------------------------------ 編輯功能 ------------------------------ */

function EditFeatureModal({ feature, onClose }: { feature: Feature; onClose: () => void }) {
  const qc = useQueryClient()
  const [status, setStatus] = useState<Feature['status']>(feature.status)
  const [err, setErr] = useState('')

  const save = useMutation({
    mutationFn: () => api.patch(`/features/${feature.id}`, { status }),
    onSuccess: () => {
      qc.invalidateQueries({ queryKey: ['features'] })
      toastOk(`已更新功能「${feature.name}」狀態`)
      onClose()
    },
    onError: (e) => setErr(apiError(e, '更新失敗')),
  })

  return (
    <Modal id="relation-edit-feature-modal" isOpen onClose={onClose} placement="center">
      <ModalContent id="relation-edit-feature-content">
        <ModalHeader id="relation-edit-feature-header" className="font-display">
          調整功能 · {feature.code}
        </ModalHeader>
        <ModalBody id="relation-edit-feature-body" className="gap-3">
          <div id="relation-edit-feature-meta" className="text-sm text-content-muted">
            {feature.name}（單位：{feature.unit} · 模式：{feature.mode}）
          </div>
          <Select
            id="relation-edit-feature-status"
            label="功能狀態"
            variant="bordered"
            selectedKeys={[status]}
            onChange={(e) => e.target.value && setStatus(e.target.value as Feature['status'])}
          >
            <SelectItem key="active">active</SelectItem>
            <SelectItem key="beta">beta</SelectItem>
            <SelectItem key="disabled">disabled</SelectItem>
          </Select>
          {err && <p className="text-sm text-danger">{err}</p>}
        </ModalBody>
        <ModalFooter id="relation-edit-feature-footer">
          <Button id="relation-edit-feature-cancel" variant="flat" onPress={onClose}>
            取消
          </Button>
          <Button id="relation-edit-feature-save" color="primary" isLoading={save.isPending} onPress={() => save.mutate()}>
            儲存
          </Button>
        </ModalFooter>
      </ModalContent>
    </Modal>
  )
}

/* -------------------------- 編輯方案 + 配額 -------------------------- */

function EditPlanAndQuotasModal({ plan, features, onClose }: { plan: Plan; features: Feature[]; onClose: () => void }) {
  const qc = useQueryClient()
  const { confirm, dialog } = useConfirm()
  const [form, setForm] = useState({
    name: plan.name,
    description: plan.description ?? '',
    price_monthly: String(plan.price_monthly),
    currency: plan.currency,
    status: plan.status,
    is_public: plan.is_public ?? true,
  })
  const [featureId, setFeatureId] = useState('')
  const [quotaForm, setQuotaForm] = useState({ included_quota: '', overage_unit_price: '', rate_limit_per_min: '' })
  const [err, setErr] = useState('')

  const refresh = () => {
    qc.invalidateQueries({ queryKey: ['plans'] })
    qc.invalidateQueries({ queryKey: ['features'] })
  }

  const savePlan = useMutation({
    mutationFn: () =>
      api.put(`/plans/${plan.id}`, {
        name: form.name.trim(),
        description: form.description.trim() || null,
        price_monthly: Number(form.price_monthly),
        currency: form.currency.trim().toUpperCase(),
        status: form.status,
        is_public: form.is_public,
      }),
    onSuccess: () => {
      refresh()
      toastOk(`已更新方案「${form.name.trim()}」`)
      onClose()
    },
    onError: (e) => setErr(apiError(e, '更新方案失敗')),
  })

  const upsertQuota = useMutation({
    mutationFn: () =>
      api.put(`/plans/${plan.id}/quotas`, {
        feature_id: Number(featureId),
        included_quota: quotaForm.included_quota === '' ? null : Number(quotaForm.included_quota),
        overage_unit_price: quotaForm.overage_unit_price === '' ? null : Number(quotaForm.overage_unit_price),
        overage_block_size: 1,
        overage_cap: null,
        rate_limit_per_min: quotaForm.rate_limit_per_min === '' ? null : Number(quotaForm.rate_limit_per_min),
      }),
    onSuccess: () => {
      refresh()
      setFeatureId('')
      setQuotaForm({ included_quota: '', overage_unit_price: '', rate_limit_per_min: '' })
      toastOk('已更新功能配額')
    },
    onError: (e) => toastApiError('配額更新失敗', e),
  })

  const removeQuota = useMutation({
    mutationFn: (fid: number) => api.delete(`/plans/${plan.id}/quotas/${fid}`),
    onSuccess: () => {
      refresh()
      toastOk('已移除功能配額')
    },
    onError: (e) => toastApiError('移除失敗', e),
  })

  return (
    <>
      <Modal id="relation-edit-plan-modal" isOpen onClose={onClose} size="2xl" placement="center" scrollBehavior="inside">
        <ModalContent id="relation-edit-plan-content">
          <ModalHeader id="relation-edit-plan-header" className="font-display">
            編輯方案與配額 · {plan.code}
          </ModalHeader>
          <ModalBody id="relation-edit-plan-body" className="gap-4">
            <div id="relation-edit-plan-basic" className="space-y-3">
              <div className="grid grid-cols-2 gap-3">
                <Input
                  id="relation-edit-plan-name"
                  label="名稱"
                  variant="bordered"
                  value={form.name}
                  onValueChange={(v) => setForm({ ...form, name: v })}
                />
                <div className="grid grid-cols-2 gap-2">
                  <Input
                    id="relation-edit-plan-price"
                    label="月費"
                    type="number"
                    variant="bordered"
                    value={form.price_monthly}
                    onValueChange={(v) => setForm({ ...form, price_monthly: v })}
                  />
                  <Input
                    id="relation-edit-plan-currency"
                    label="幣別"
                    variant="bordered"
                    value={form.currency}
                    onValueChange={(v) => setForm({ ...form, currency: v })}
                  />
                </div>
              </div>
              <Textarea
                id="relation-edit-plan-desc"
                label="服務說明(選填)"
                variant="bordered"
                minRows={2}
                value={form.description}
                onValueChange={(v) => setForm({ ...form, description: v })}
              />
              <Switch
                id="relation-edit-plan-public"
                size="sm"
                isSelected={form.is_public}
                onValueChange={(v) => setForm({ ...form, is_public: v })}
              >
                <span className="text-sm text-content">開放會員自助訂閱</span>
              </Switch>
            </div>

            <div id="relation-edit-plan-quotas" className="rounded-md border border-border-soft p-3">
              <div className="mb-2 text-sm font-semibold text-content">已關聯功能與配額</div>
              {plan.plan_feature_quotas?.length ? (
                <div className="mb-3 space-y-1.5">
                  {plan.plan_feature_quotas.map((q) => (
                    <div
                      key={q.id}
                      id={`relation-edit-plan-quota-row-${q.feature_id}`}
                      className="flex items-center justify-between rounded bg-surface px-3 py-1.5 text-xs"
                    >
                      <div className="flex flex-wrap items-center gap-2">
                        <span className="font-mono text-accent">{q.feature?.code ?? `#${q.feature_id}`}</span>
                        <span className="text-content-muted">內含 {q.included_quota === null ? '∞' : fmtNum(q.included_quota)}</span>
                        <span className="text-content-muted">超量 {q.overage_unit_price ?? '硬上限'}</span>
                        <span className="text-content-muted">RL/min {q.rate_limit_per_min ?? '—'}</span>
                      </div>
                      <Button
                        id={`relation-edit-plan-quota-del-${q.feature_id}`}
                        size="sm"
                        variant="light"
                        color="danger"
                        onPress={async () => {
                          const ok = await confirm({
                            title: '移除功能配額',
                            body: `確定從「${plan.name}」移除 ${q.feature?.code ?? `#${q.feature_id}`}？此方案的訂閱戶將無法再呼叫該功能。`,
                            confirmLabel: '移除',
                          })
                          if (ok) removeQuota.mutate(q.feature_id)
                        }}
                      >
                        移除
                      </Button>
                    </div>
                  ))}
                </div>
              ) : (
                <p className="mb-3 text-xs text-content-faint">尚無綁定功能。</p>
              )}

              <div className="grid grid-cols-2 gap-2 sm:grid-cols-4">
                <Select
                  id="relation-edit-plan-add-feat"
                  label="功能"
                  size="sm"
                  variant="bordered"
                  selectedKeys={featureId ? [featureId] : []}
                  onChange={(e) => setFeatureId(e.target.value)}
                >
                  {features.map((f) => (
                    <SelectItem key={String(f.id)}>{f.code}</SelectItem>
                  ))}
                </Select>
                <Input
                  id="relation-edit-plan-add-inc"
                  label="內含(空=∞)"
                  size="sm"
                  type="number"
                  variant="bordered"
                  value={quotaForm.included_quota}
                  onValueChange={(v) => setQuotaForm({ ...quotaForm, included_quota: v })}
                />
                <Input
                  id="relation-edit-plan-add-over"
                  label="超量單價"
                  size="sm"
                  type="number"
                  variant="bordered"
                  value={quotaForm.overage_unit_price}
                  onValueChange={(v) => setQuotaForm({ ...quotaForm, overage_unit_price: v })}
                />
                <Input
                  id="relation-edit-plan-add-rl"
                  label="RL/min"
                  size="sm"
                  type="number"
                  variant="bordered"
                  value={quotaForm.rate_limit_per_min}
                  onValueChange={(v) => setQuotaForm({ ...quotaForm, rate_limit_per_min: v })}
                />
              </div>
              <div className="mt-2 flex justify-end">
                <Button
                  id="relation-edit-plan-quota-save"
                  size="sm"
                  variant="flat"
                  color="primary"
                  isDisabled={!featureId}
                  isLoading={upsertQuota.isPending}
                  onPress={() => upsertQuota.mutate()}
                >
                  新增 / 更新配額
                </Button>
              </div>
            </div>

            {err && <p className="text-sm text-danger">{err}</p>}
          </ModalBody>
          <ModalFooter id="relation-edit-plan-footer">
            <Button id="relation-edit-plan-cancel" variant="flat" onPress={onClose}>
              關閉
            </Button>
            <Button id="relation-edit-plan-save" color="primary" isLoading={savePlan.isPending} onPress={() => savePlan.mutate()}>
              儲存方案變更
            </Button>
          </ModalFooter>
        </ModalContent>
      </Modal>
      {dialog}
    </>
  )
}

/* ------------------------------ 編輯訂閱 ------------------------------ */

function EditSubscriptionModal({ sub, plans, onClose }: { sub: Subscription; plans: Plan[]; onClose: () => void }) {
  const qc = useQueryClient()
  const { confirm, dialog } = useConfirm()
  const [planId, setPlanId] = useState(String(sub.plan_id))

  const refresh = () => {
    qc.invalidateQueries({ queryKey: ['subscriptions'] })
    qc.invalidateQueries({ queryKey: ['plans'] })
  }

  const changePlan = useMutation({
    mutationFn: () => api.put(`/subscriptions/${sub.id}`, { plan_id: Number(planId) }),
    onSuccess: () => {
      refresh()
      toastOk(`已變更訂閱 #${sub.id} 的方案`)
      onClose()
    },
    onError: (e) => toastApiError('變更方案失敗', e),
  })

  const runAction = useMutation({
    mutationFn: (act: 'suspend' | 'resume' | 'cancel') => api.post(`/subscriptions/${sub.id}/${act}`, {}),
    onSuccess: (_r, act) => {
      refresh()
      toastOk(act === 'suspend' ? '已暫停訂閱' : act === 'resume' ? '已恢復訂閱' : '已取消訂閱')
      onClose()
    },
    onError: (e) => toastApiError('操作失敗', e),
  })

  return (
    <>
      <Modal id="relation-edit-sub-modal" isOpen onClose={onClose} placement="center">
        <ModalContent id="relation-edit-sub-content">
          <ModalHeader id="relation-edit-sub-header" className="font-display">
            調整訂閱 · #{sub.id}
          </ModalHeader>
          <ModalBody id="relation-edit-sub-body" className="gap-3">
            <div className="text-sm text-content-muted">
              客戶：{sub.member?.name ?? `#${sub.member_id}`} · 目前狀態：<span className="font-mono">{sub.status}</span>
            </div>
            <Select
              id="relation-edit-sub-plan"
              label="切換方案"
              variant="bordered"
              selectedKeys={planId ? [planId] : []}
              onChange={(e) => setPlanId(e.target.value)}
            >
              {plans.filter((p) => p.status === 'active').map((p) => (
                <SelectItem key={String(p.id)}>{`${p.name} (${p.code})`}</SelectItem>
              ))}
            </Select>
            <div id="relation-edit-sub-actions" className="flex flex-wrap gap-2 pt-2">
              {sub.status === 'active' && (
                <Button
                  id="relation-edit-sub-suspend"
                  size="sm"
                  variant="flat"
                  color="warning"
                  isLoading={runAction.isPending}
                  onPress={async () => {
                    const ok = await confirm({
                      title: '暫停訂閱',
                      body: `暫停後「${sub.member?.name ?? `#${sub.member_id}`}」的 API 呼叫會立刻被拒絕。`,
                      confirmLabel: '暫停',
                    })
                    if (ok) runAction.mutate('suspend')
                  }}
                >
                  暫停訂閱
                </Button>
              )}
              {sub.status === 'suspended' && (
                <Button
                  id="relation-edit-sub-resume"
                  size="sm"
                  variant="flat"
                  color="success"
                  isLoading={runAction.isPending}
                  onPress={() => runAction.mutate('resume')}
                >
                  恢復訂閱
                </Button>
              )}
              {sub.status !== 'canceled' && (
                <Button
                  id="relation-edit-sub-cancel-sub"
                  size="sm"
                  variant="flat"
                  color="danger"
                  isLoading={runAction.isPending}
                  onPress={async () => {
                    const ok = await confirm({
                      title: '取消訂閱',
                      body: `取消後無法恢復，客戶需重新建立訂閱才能再使用。`,
                      phrase: String(sub.member?.name ?? sub.id),
                      confirmLabel: '取消訂閱',
                    })
                    if (ok) runAction.mutate('cancel')
                  }}
                >
                  取消訂閱
                </Button>
              )}
            </div>
          </ModalBody>
          <ModalFooter id="relation-edit-sub-footer">
            <Button id="relation-edit-sub-close" variant="flat" onPress={onClose}>
              關閉
            </Button>
            <Button
              id="relation-edit-sub-save"
              color="primary"
              isDisabled={!planId || Number(planId) === sub.plan_id}
              isLoading={changePlan.isPending}
              onPress={() => changePlan.mutate()}
            >
              套用方案變更
            </Button>
          </ModalFooter>
        </ModalContent>
      </Modal>
      {dialog}
    </>
  )
}

/* ----------------------------- 管理 API Key ----------------------------- */

function EditApiKeyModal({ apiKey, onClose }: { apiKey: ApiKey; onClose: () => void }) {
  const qc = useQueryClient()
  const { confirm, dialog } = useConfirm()
  const [grace, setGrace] = useState('24')
  const [plaintext, setPlaintext] = useState<string | null>(null)

  const rotate = useMutation({
    mutationFn: () => api.post<{ plaintext: string }>(`/api-keys/${apiKey.id}/rotate`, { grace_hours: Number(grace) }),
    onSuccess: (r) => {
      qc.invalidateQueries({ queryKey: ['api-keys'] })
      setPlaintext(r.data.plaintext)
      toastOk(`已輪換金鑰「${apiKey.name}」`)
    },
    onError: (e) => toastApiError('輪換失敗', e),
  })

  const revoke = useMutation({
    mutationFn: () => api.delete(`/api-keys/${apiKey.id}`),
    onSuccess: () => {
      qc.invalidateQueries({ queryKey: ['api-keys'] })
      toastOk(`已撤銷金鑰「${apiKey.name}」`)
      onClose()
    },
    onError: (e) => toastApiError('撤銷失敗', e),
  })

  return (
    <>
      <Modal id="relation-edit-key-modal" isOpen onClose={onClose} placement="center">
        <ModalContent id="relation-edit-key-content">
          <ModalHeader id="relation-edit-key-header" className="font-display">
            管理 API Key · {apiKey.name}
          </ModalHeader>
          <ModalBody id="relation-edit-key-body" className="gap-3">
            {plaintext ? (
              <div className="space-y-2">
                <p className="text-sm text-content-muted">新金鑰明文（僅顯示一次）：</p>
                <Snippet id="relation-edit-key-snippet" symbol="" variant="bordered" className="w-full" classNames={{ pre: 'font-mono text-xs break-all whitespace-pre-wrap' }}>
                  {plaintext}
                </Snippet>
              </div>
            ) : (
              <>
                <div className="text-sm text-content-muted">
                  前綴：<span className="font-mono text-accent">{apiKey.key_prefix}…</span> · 訂閱：
                  <span className="font-mono">#{apiKey.subscription_id}</span>
                </div>
                {apiKey.status === 'active' && (
                  <div className="space-y-2 rounded-md border border-border-soft p-3">
                    <div className="text-xs font-semibold text-content">輪換金鑰（沿用 IP 白名單）</div>
                    <Select
                      id="relation-edit-key-grace"
                      label="舊金鑰寬限期"
                      size="sm"
                      variant="bordered"
                      selectedKeys={[grace]}
                      onChange={(e) => e.target.value && setGrace(e.target.value)}
                    >
                      <SelectItem key="0">立刻失效</SelectItem>
                      <SelectItem key="1">1 小時</SelectItem>
                      <SelectItem key="24">24 小時（建議）</SelectItem>
                      <SelectItem key="72">3 天</SelectItem>
                      <SelectItem key="168">7 天</SelectItem>
                    </Select>
                    <div className="flex justify-between pt-1">
                      <Button
                        id="relation-edit-key-revoke"
                        size="sm"
                        variant="flat"
                        color="danger"
                        isLoading={revoke.isPending}
                        onPress={async () => {
                          const ok = await confirm({
                            title: '撤銷 API 金鑰',
                            body: `金鑰 ${apiKey.key_prefix}… 將立即失效且不可復原。`,
                            phrase: apiKey.name,
                            confirmLabel: '撤銷',
                          })
                          if (ok) revoke.mutate()
                        }}
                      >
                        撤銷金鑰
                      </Button>
                      <Button id="relation-edit-key-rotate" size="sm" color="primary" isLoading={rotate.isPending} onPress={() => rotate.mutate()}>
                        發行新金鑰
                      </Button>
                    </div>
                  </div>
                )}
              </>
            )}
          </ModalBody>
          <ModalFooter id="relation-edit-key-footer">
            <Button id="relation-edit-key-close" variant="flat" onPress={onClose}>
              關閉
            </Button>
          </ModalFooter>
        </ModalContent>
      </Modal>
      {dialog}
    </>
  )
}
