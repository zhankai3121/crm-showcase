import { useCallback, useMemo, useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import {
  Button,
  Chip,
  Input,
  Modal,
  ModalBody,
  ModalContent,
  ModalFooter,
  ModalHeader,
  Select,
  SelectItem,
  Switch,
  Textarea,
  useDisclosure,
} from '@heroui/react'
import type { ColumnDef } from '@tanstack/react-table'
import { api, apiError } from '@/lib/api'
import { toastApiError, toastOk } from '@/lib/toast'
import { useConfirm } from '@/components/ui/ConfirmDialog'
import type { Feature, Plan } from '@/lib/types'
import { PageHeader } from '@/components/ui/PageHeader'
import { QueryState } from '@/components/ui/QueryState'
import { DataTable } from '@/components/ui/DataTable'
import { StatusChip } from '@/components/ui/StatusChip'
import { fmtMoney, fmtNum } from '@/lib/format'

export default function Plans() {
  const qc = useQueryClient()
  const create = useDisclosure()
  const { confirm, dialog } = useConfirm()
  const [editPlan, setEditPlan] = useState<Plan | null>(null)
  const [quotaPlan, setQuotaPlan] = useState<Plan | null>(null)

  const { data, isLoading, error } = useQuery({
    queryKey: ['plans'],
    queryFn: async () => (await api.get<Plan[]>('/plans')).data,
  })

  const archive = useMutation({
    mutationFn: (plan: Plan) => api.delete(`/plans/${plan.id}`),
    onSuccess: (_r, plan) => {
      qc.invalidateQueries({ queryKey: ['plans'] })
      toastOk(`已封存方案「${plan.name}」`, '既有訂閱沿用原方案,新訂閱與轉入都會被擋下。')
    },
    onError: (e) => toastApiError('封存失敗', e),
  })

  // 封存會影響既有訂閱戶的可選方案 → 先講清楚影響範圍(影響幾筆訂閱)再執行。
  const askArchive = useCallback(async (plan: Plan) => {
    const ok = await confirm({
      title: '封存方案',
      body: (
        <>
          「{plan.name}」封存後<strong>不再接受新訂閱、也不可轉入</strong>;
          目前有 <span className="font-mono text-accent">{plan.subscriptions_count ?? 0}</span> 筆訂閱沿用此方案,
          它們不受影響。
        </>
      ),
      confirmLabel: '封存方案',
    })
    if (ok) archive.mutate(plan)
  }, [confirm, archive])

  const columns = useMemo<ColumnDef<Plan>[]>(
    () => [
      { header: 'Code', accessorKey: 'code', cell: ({ getValue }) => <span className="font-mono text-accent">{getValue<string>()}</span> },
      {
        header: '名稱',
        accessorKey: 'name',
        cell: ({ row }) => (
          <div>
            <div>{row.original.name}</div>
            {row.original.description && (
              <div className="mt-0.5 line-clamp-1 max-w-xs text-xs text-content-faint">{row.original.description}</div>
            )}
          </div>
        ),
      },
      { header: '月費', accessorKey: 'price_monthly', cell: ({ row }) => <span className="font-mono">{fmtMoney(row.original.price_monthly, row.original.currency)}</span> },
      { header: '功能數', accessorKey: 'plan_feature_quotas', cell: ({ row }) => <span className="font-mono">{row.original.plan_feature_quotas?.length ?? 0}</span> },
      { header: '訂閱', accessorKey: 'subscriptions_count', cell: ({ getValue }) => <span className="font-mono">{getValue<number>() ?? 0}</span> },
      {
        header: '會員自助',
        id: 'is_public',
        cell: ({ row }) => {
          const published = row.original.status === 'active' && (row.original.is_public ?? true)
          return (
            <Chip
              id={`admin-plan-public-chip-${row.original.code}`}
              size="sm"
              variant="flat"
              color={published ? 'success' : 'default'}
            >
              {published ? '已上架' : '未上架'}
            </Chip>
          )
        },
      },
      { header: '狀態', accessorKey: 'status', cell: ({ getValue }) => <StatusChip status={getValue<string>()} /> },
      {
        header: '',
        id: 'actions',
        cell: ({ row }) => (
          <div className="flex justify-end gap-2">
            <Button id={`admin-plan-edit-btn-${row.original.code}`} size="sm" variant="flat" onPress={() => setEditPlan(row.original)}>
              編輯
            </Button>
            <Button id={`admin-plan-quota-btn-${row.original.code}`} size="sm" variant="flat" onPress={() => setQuotaPlan(row.original)}>
              配額
            </Button>
            {row.original.status === 'active' && (
              <Button id={`admin-plan-archive-btn-${row.original.code}`} size="sm" variant="flat" color="danger" onPress={() => askArchive(row.original)}>
                封存
              </Button>
            )}
          </div>
        ),
      },
    ],
    [askArchive],
  )

  return (
    <div id="admin-plans-page">
      <PageHeader
        title="方案"
        subtitle="訂閱層級、配額與會員自助上架管理"
        actions={
          <Button id="admin-plans-create-btn" color="primary" onPress={create.onOpen}>
            新增方案
          </Button>
        }
      />
      <QueryState isLoading={isLoading} error={error} empty={data?.length === 0}>
        {data && <DataTable columns={columns} data={data} />}
      </QueryState>

      <CreatePlanModal disc={create} onDone={() => qc.invalidateQueries({ queryKey: ['plans'] })} />
      {editPlan && <EditPlanModal plan={editPlan} onClose={() => setEditPlan(null)} onDone={() => qc.invalidateQueries({ queryKey: ['plans'] })} />}
      {quotaPlan && <QuotaModal plan={quotaPlan} onClose={() => setQuotaPlan(null)} />}
      {dialog}
    </div>
  )
}

function CreatePlanModal({ disc, onDone }: { disc: ReturnType<typeof useDisclosure>; onDone: () => void }) {
  const [form, setForm] = useState({ code: '', name: '', description: '', price_monthly: '', currency: 'TWD', is_public: true })
  const [err, setErr] = useState('')

  const create = useMutation({
    mutationFn: () =>
      api.post<Plan>('/plans', {
        ...form,
        description: form.description.trim() || null,
        price_monthly: Number(form.price_monthly),
      }),
    onSuccess: (res) => {
      onDone()
      toastOk(`已建立方案「${res.data.name}」`, '可點該方案的「配額」綁定要包含的服務模組。')
      setForm({ code: '', name: '', description: '', price_monthly: '', currency: 'TWD', is_public: true })
      setErr('')
      disc.onClose()
    },
    onError: (e) => setErr(apiError(e, '建立失敗')),
  })

  return (
    <Modal id="admin-create-plan-modal" isOpen={disc.isOpen} onOpenChange={disc.onOpenChange} placement="center">
      <ModalContent id="admin-create-plan-modal-content">
        {(close) => (
          <>
            <ModalHeader id="admin-create-plan-modal-header" className="font-display">
              新增方案
            </ModalHeader>
            <ModalBody id="admin-create-plan-modal-body" className="gap-3">
              <Input
                id="admin-plan-create-code"
                label="Code"
                placeholder="例如 starter、pro"
                variant="bordered"
                value={form.code}
                onValueChange={(v) => setForm({ ...form, code: v })}
              />
              <Input
                id="admin-plan-create-name"
                label="名稱"
                placeholder="例如 專業版"
                variant="bordered"
                value={form.name}
                onValueChange={(v) => setForm({ ...form, name: v })}
              />
              <Textarea
                id="admin-plan-create-desc"
                label="服務說明(選填)"
                placeholder="顯示在會員端方案卡片上的介紹文字"
                variant="bordered"
                minRows={2}
                value={form.description}
                onValueChange={(v) => setForm({ ...form, description: v })}
              />
              <div className="grid grid-cols-2 gap-3">
                <Input
                  id="admin-plan-create-price"
                  label="月費"
                  type="number"
                  variant="bordered"
                  value={form.price_monthly}
                  onValueChange={(v) => setForm({ ...form, price_monthly: v })}
                />
                <Input
                  id="admin-plan-create-currency"
                  label="幣別"
                  variant="bordered"
                  value={form.currency}
                  onValueChange={(v) => setForm({ ...form, currency: v })}
                />
              </div>
              <Switch
                id="admin-plan-create-public-switch"
                size="sm"
                isSelected={form.is_public}
                onValueChange={(v) => setForm({ ...form, is_public: v })}
              >
                <span className="text-sm text-content">開放會員在自助端訂閱此方案</span>
              </Switch>
              {err && (
                <p id="admin-plan-create-error" className="text-sm text-danger">
                  {err}
                </p>
              )}
            </ModalBody>
            <ModalFooter id="admin-create-plan-modal-footer">
              <Button id="admin-plan-create-cancel-btn" variant="flat" onPress={close}>
                取消
              </Button>
              <Button
                id="admin-plan-create-submit-btn"
                color="primary"
                isDisabled={!form.code.trim() || !form.name.trim() || form.price_monthly === ''}
                isLoading={create.isPending}
                onPress={() => create.mutate()}
              >
                建立
              </Button>
            </ModalFooter>
          </>
        )}
      </ModalContent>
    </Modal>
  )
}

function EditPlanModal({ plan, onClose, onDone }: { plan: Plan; onClose: () => void; onDone: () => void }) {
  const [form, setForm] = useState({
    name: plan.name,
    description: plan.description ?? '',
    price_monthly: String(plan.price_monthly),
    currency: plan.currency,
    status: plan.status,
    is_public: plan.is_public ?? true,
  })
  const [err, setErr] = useState('')

  const save = useMutation({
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
      onDone()
      toastOk(`已更新方案「${form.name.trim()}」`)
      onClose()
    },
    onError: (e) => setErr(apiError(e, '更新失敗')),
  })

  return (
    <Modal id="admin-edit-plan-modal" isOpen onClose={onClose} placement="center">
      <ModalContent id="admin-edit-plan-modal-content">
        <ModalHeader id="admin-edit-plan-modal-header" className="font-display">
          編輯方案 · {plan.code}
        </ModalHeader>
        <ModalBody id="admin-edit-plan-modal-body" className="gap-3">
          <Input
            id="admin-plan-edit-name"
            label="名稱"
            variant="bordered"
            value={form.name}
            onValueChange={(v) => setForm({ ...form, name: v })}
          />
          <Textarea
            id="admin-plan-edit-desc"
            label="服務說明(選填)"
            variant="bordered"
            minRows={2}
            value={form.description}
            onValueChange={(v) => setForm({ ...form, description: v })}
          />
          <div className="grid grid-cols-2 gap-3">
            <Input
              id="admin-plan-edit-price"
              label="月費"
              type="number"
              variant="bordered"
              value={form.price_monthly}
              onValueChange={(v) => setForm({ ...form, price_monthly: v })}
            />
            <Input
              id="admin-plan-edit-currency"
              label="幣別"
              variant="bordered"
              value={form.currency}
              onValueChange={(v) => setForm({ ...form, currency: v })}
            />
          </div>
          <Select
            id="admin-plan-edit-status"
            label="方案狀態"
            variant="bordered"
            selectedKeys={[form.status]}
            onChange={(e) => e.target.value && setForm({ ...form, status: e.target.value as Plan['status'] })}
          >
            <SelectItem key="active">active(啟用)</SelectItem>
            <SelectItem key="archived">archived(封存)</SelectItem>
          </Select>
          <Switch
            id="admin-plan-edit-public-switch"
            size="sm"
            isSelected={form.is_public}
            onValueChange={(v) => setForm({ ...form, is_public: v })}
          >
            <span className="text-sm text-content">開放會員在自助端訂閱此方案</span>
          </Switch>
          {err && (
            <p id="admin-plan-edit-error" className="text-sm text-danger">
              {err}
            </p>
          )}
        </ModalBody>
        <ModalFooter id="admin-edit-plan-modal-footer">
          <Button id="admin-plan-edit-cancel-btn" variant="flat" onPress={onClose}>
            取消
          </Button>
          <Button
            id="admin-plan-edit-submit-btn"
            color="primary"
            isDisabled={!form.name.trim() || form.price_monthly === ''}
            isLoading={save.isPending}
            onPress={() => save.mutate()}
          >
            儲存變更
          </Button>
        </ModalFooter>
      </ModalContent>
    </Modal>
  )
}

function QuotaModal({ plan, onClose }: { plan: Plan; onClose: () => void }) {
  const qc = useQueryClient()
  const { data: features } = useQuery({ queryKey: ['features'], queryFn: async () => (await api.get<Feature[]>('/features')).data })
  const { data: full } = useQuery({ queryKey: ['plan', plan.id], queryFn: async () => (await api.get<Plan>(`/plans/${plan.id}`)).data })

  const [featureId, setFeatureId] = useState('')
  const [vals, setVals] = useState({ included_quota: '', overage_unit_price: '', overage_block_size: '1', overage_cap: '', rate_limit_per_min: '' })

  const refresh = () => {
    qc.invalidateQueries({ queryKey: ['plan', plan.id] })
    qc.invalidateQueries({ queryKey: ['plans'] })
  }

  const { confirm: confirmQuota, dialog: quotaDialog } = useConfirm()

  const upsert = useMutation({
    mutationFn: () =>
      api.put(`/plans/${plan.id}/quotas`, {
        feature_id: Number(featureId),
        included_quota: vals.included_quota === '' ? null : Number(vals.included_quota),
        overage_unit_price: vals.overage_unit_price === '' ? null : Number(vals.overage_unit_price),
        overage_block_size: Number(vals.overage_block_size || 1),
        overage_cap: vals.overage_cap === '' ? null : Number(vals.overage_cap),
        rate_limit_per_min: vals.rate_limit_per_min === '' ? null : Number(vals.rate_limit_per_min),
      }),
    onSuccess: refresh,
  })

  const remove = useMutation({
    mutationFn: (fid: number) => api.delete(`/plans/${plan.id}/quotas/${fid}`),
    onSuccess: () => {
      refresh()
      toastOk('已移除配額', '此方案的訂閱戶將無法再呼叫該功能。')
    },
    onError: (e) => toastApiError('移除失敗', e),
  })

  return (
    <>
    <Modal isOpen onClose={onClose} size="2xl" placement="center" scrollBehavior="inside">
      <ModalContent>
        <ModalHeader className="font-display">{plan.name} · 配額</ModalHeader>
        <ModalBody className="gap-4">
          <div className="overflow-x-auto rounded-md border border-border-soft">
            <table className="w-full min-w-[520px] text-sm">
              <thead>
                <tr className="border-b border-border text-xs uppercase text-content-muted">
                  <th className="px-3 py-2 text-left">功能</th>
                  <th className="px-3 py-2 text-right">內含</th>
                  <th className="px-3 py-2 text-right">超量單價</th>
                  <th className="px-3 py-2 text-right">區塊</th>
                  <th className="px-3 py-2 text-right">超量上限</th>
                  <th className="px-3 py-2 text-right">RL/min</th>
                  <th className="px-3 py-2" />
                </tr>
              </thead>
              <tbody>
                {full?.plan_feature_quotas?.length ? (
                  full.plan_feature_quotas.map((q) => (
                    <tr key={q.id} className="border-b border-border-soft last:border-0">
                      <td className="px-3 py-2 font-mono text-accent">{q.feature?.code}</td>
                      <td className="px-3 py-2 text-right font-mono">{q.included_quota === null ? '∞' : fmtNum(q.included_quota)}</td>
                      <td className="px-3 py-2 text-right font-mono">{q.overage_unit_price ?? '硬上限'}</td>
                      <td className="px-3 py-2 text-right font-mono">{q.overage_block_size}</td>
                      <td className="px-3 py-2 text-right font-mono">{q.overage_cap === null ? '∞' : fmtNum(q.overage_cap)}</td>
                      <td className="px-3 py-2 text-right font-mono">{q.rate_limit_per_min ?? '—'}</td>
                      <td className="px-3 py-2 text-right">
                        <Button
                          size="sm"
                          variant="light"
                          color="danger"
                          onPress={async () => {
                            const ok = await confirmQuota({
                              title: '移除功能配額',
                              body: (
                                <>
                                  「{plan.name}」將不再包含 <span className="font-mono text-accent">{q.feature?.code}</span>,
                                  此方案的訂閱戶呼叫該功能會收到 403。
                                </>
                              ),
                              confirmLabel: '移除配額',
                            })
                            if (ok) remove.mutate(q.feature_id)
                          }}
                        >
                          移除
                        </Button>
                      </td>
                    </tr>
                  ))
                ) : (
                  <tr>
                    <td colSpan={7} className="px-3 py-4 text-center text-content-faint">
                      尚無配額
                    </td>
                  </tr>
                )}
              </tbody>
            </table>
          </div>

          <div className="rounded-md border border-border-soft p-4">
            <div className="mb-3 text-sm font-semibold text-content">新增 / 更新配額</div>
            <div className="grid grid-cols-2 gap-3 sm:grid-cols-3">
              <Select
                label="功能"
                size="sm"
                variant="bordered"
                selectedKeys={featureId ? [featureId] : []}
                onChange={(e) => setFeatureId(e.target.value)}
              >
                {(features ?? []).map((f) => (
                  <SelectItem key={String(f.id)}>{f.code}</SelectItem>
                ))}
              </Select>
              <Input label="內含(空=∞)" size="sm" type="number" variant="bordered" value={vals.included_quota} onValueChange={(v) => setVals({ ...vals, included_quota: v })} />
              <Input label="超量單價(空=硬上限)" size="sm" type="number" variant="bordered" value={vals.overage_unit_price} onValueChange={(v) => setVals({ ...vals, overage_unit_price: v })} />
              <Input label="區塊大小" size="sm" type="number" variant="bordered" value={vals.overage_block_size} onValueChange={(v) => setVals({ ...vals, overage_block_size: v })} />
              <Input label="超量上限(空=無限)" size="sm" type="number" variant="bordered" value={vals.overage_cap} onValueChange={(v) => setVals({ ...vals, overage_cap: v })} />
              <Input label="RL/min(空=無)" size="sm" type="number" variant="bordered" value={vals.rate_limit_per_min} onValueChange={(v) => setVals({ ...vals, rate_limit_per_min: v })} />
            </div>
            <div className="mt-3 flex justify-end">
              <Button size="sm" color="primary" isDisabled={!featureId} isLoading={upsert.isPending} onPress={() => upsert.mutate()}>
                儲存配額
              </Button>
            </div>
          </div>
        </ModalBody>
        <ModalFooter>
          <Button variant="flat" onPress={onClose}>
            關閉
          </Button>
        </ModalFooter>
      </ModalContent>
    </Modal>
    {quotaDialog}
    </>
  )
}
