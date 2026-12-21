import { useMemo, useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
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
  Textarea,
  useDisclosure,
} from '@heroui/react'
import type { ColumnDef } from '@tanstack/react-table'
import { api, apiError } from '@/lib/api'
import { toastApiError, toastOk } from '@/lib/toast'
import type { Feature } from '@/lib/types'
import { PageHeader } from '@/components/ui/PageHeader'
import { QueryState } from '@/components/ui/QueryState'
import { DataTable } from '@/components/ui/DataTable'

const STATUSES = ['active', 'disabled', 'beta']
const UNITS: { key: Feature['unit']; label: string }[] = [
  { key: 'requests', label: 'requests(次數)' },
  { key: 'characters', label: 'characters(字數)' },
  { key: 'minutes', label: 'minutes(分鐘)' },
  { key: 'one_time', label: 'one_time(一次性)' },
]
const MODES: { key: Feature['mode']; label: string }[] = [
  { key: 'sync', label: 'sync(同步)' },
  { key: 'async', label: 'async(非同步佇列)' },
]

export default function Features() {
  const qc = useQueryClient()
  const create = useDisclosure()
  const [syncMsg, setSyncMsg] = useState('')

  const { data, isLoading, error } = useQuery({
    queryKey: ['features'],
    queryFn: async () => (await api.get<Feature[]>('/features')).data,
  })

  const setStatus = useMutation({
    mutationFn: ({ id, status }: { id: number; status: string }) => api.patch(`/features/${id}`, { status }),
    onSuccess: () => qc.invalidateQueries({ queryKey: ['features'] }),
    onError: (e) => toastApiError('更新狀態失敗', e),
  })

  const sync = useMutation({
    mutationFn: () => api.post<{ exit: number; output: string }>('/features/sync'),
    onSuccess: (r) => {
      setSyncMsg(r.data.output || '同步完成')
      qc.invalidateQueries({ queryKey: ['features'] })
    },
    onError: (e) => setSyncMsg(apiError(e, '同步失敗(api 可能尚未建好)')),
  })

  const columns = useMemo<ColumnDef<Feature>[]>(
    () => [
      { header: 'Code', accessorKey: 'code', cell: ({ getValue }) => <span className="font-mono text-accent">{getValue<string>()}</span> },
      {
        header: '名稱',
        accessorKey: 'name',
        cell: ({ row }) => {
          const desc = typeof row.original.manifest?.description === 'string' ? row.original.manifest.description : null
          return (
            <div>
              <div>{row.original.name}</div>
              {desc && <div className="mt-0.5 text-xs text-content-faint">{desc}</div>}
            </div>
          )
        },
      },
      { header: '單位', accessorKey: 'unit', cell: ({ getValue }) => <span className="font-mono text-xs">{getValue<string>()}</span> },
      { header: '模式', accessorKey: 'mode', cell: ({ getValue }) => <span className="font-mono text-xs">{getValue<string>()}</span> },
      {
        header: '來源 / 版本',
        id: 'version',
        cell: ({ row }) => {
          const version = typeof row.original.manifest?.version === 'string' ? row.original.manifest.version : null
          const source = typeof row.original.manifest?.source === 'string' ? row.original.manifest.source : null
          return <span className="font-mono text-xs text-content-faint">{version ?? source ?? '—'}</span>
        },
      },
      { header: '方案數', accessorKey: 'plan_feature_quotas_count', cell: ({ getValue }) => <span className="font-mono">{getValue<number>() ?? 0}</span> },
      {
        header: '狀態',
        id: 'status',
        cell: ({ row }) => (
          <Select
            id={`admin-feature-status-${row.original.code}`}
            size="sm"
            variant="bordered"
            className="w-32"
            aria-label="status"
            selectedKeys={[row.original.status]}
            onChange={(e) => e.target.value && setStatus.mutate({ id: row.original.id, status: e.target.value })}
          >
            {STATUSES.map((s) => (
              <SelectItem key={s}>{s}</SelectItem>
            ))}
          </Select>
        ),
      },
    ],
    [setStatus],
  )

  return (
    <div id="admin-features-page">
      <PageHeader
        title="功能 / 服務"
        subtitle="供方案綁定與計量的服務模組(可手動新增,或從 api 同步 manifest)"
        actions={
          <div id="admin-features-actions" className="flex flex-wrap gap-2">
            <Button id="admin-features-sync-btn" variant="flat" isLoading={sync.isPending} onPress={() => sync.mutate()}>
              重新同步 manifest
            </Button>
            <Button id="admin-features-create-btn" color="primary" onPress={create.onOpen}>
              新增服務
            </Button>
          </div>
        }
      />
      {syncMsg && (
        <div
          id="admin-features-sync-msg"
          className="mb-4 rounded-md border border-border-soft bg-bg-elevated p-3 font-mono text-xs text-content-muted"
        >
          {syncMsg}
        </div>
      )}
      <QueryState isLoading={isLoading} error={error} empty={data?.length === 0}>
        {data && <DataTable columns={columns} data={data} />}
      </QueryState>

      <CreateFeatureModal disc={create} onDone={() => qc.invalidateQueries({ queryKey: ['features'] })} />
    </div>
  )
}

function CreateFeatureModal({ disc, onDone }: { disc: ReturnType<typeof useDisclosure>; onDone: () => void }) {
  const [form, setForm] = useState({
    code: '',
    name: '',
    unit: 'requests' as Feature['unit'],
    mode: 'sync' as Feature['mode'],
    status: 'active' as Feature['status'],
    description: '',
  })
  const [err, setErr] = useState('')

  const create = useMutation({
    mutationFn: () =>
      api.post<Feature>('/features', {
        ...form,
        code: form.code.trim().toLowerCase(),
        name: form.name.trim(),
        description: form.description.trim() || null,
      }),
    onSuccess: (res) => {
      onDone()
      toastOk(`已新增服務「${res.data.name}」`, '請到「方案 → 配額」將此服務加入方案,會員即可訂閱。')
      setForm({ code: '', name: '', unit: 'requests', mode: 'sync', status: 'active', description: '' })
      setErr('')
      disc.onClose()
    },
    onError: (e) => setErr(apiError(e, '建立服務失敗')),
  })

  return (
    <Modal id="admin-create-feature-modal" isOpen={disc.isOpen} onOpenChange={disc.onOpenChange} placement="center">
      <ModalContent id="admin-create-feature-modal-content">
        {(close) => (
          <>
            <ModalHeader id="admin-create-feature-modal-header" className="font-display">
              新增供訂閱的服務 / 功能
            </ModalHeader>
            <ModalBody id="admin-create-feature-modal-body" className="gap-3">
              <Input
                id="admin-feature-code-input"
                label="服務代碼 (Code)"
                placeholder="例如 ai_translate、voice_stt"
                description="小寫英數與底線/連字號;日後 api 實作同代碼模組時可自動對齊。"
                variant="bordered"
                value={form.code}
                onValueChange={(v) => setForm({ ...form, code: v })}
              />
              <Input
                id="admin-feature-name-input"
                label="服務名稱"
                placeholder="例如 AI 多語翻譯"
                variant="bordered"
                value={form.name}
                onValueChange={(v) => setForm({ ...form, name: v })}
              />
              <div className="grid grid-cols-2 gap-3">
                <Select
                  id="admin-feature-unit-select"
                  label="計量單位"
                  variant="bordered"
                  selectedKeys={[form.unit]}
                  onChange={(e) => e.target.value && setForm({ ...form, unit: e.target.value as Feature['unit'] })}
                >
                  {UNITS.map((u) => (
                    <SelectItem key={u.key}>{u.label}</SelectItem>
                  ))}
                </Select>
                <Select
                  id="admin-feature-mode-select"
                  label="呼叫模式"
                  variant="bordered"
                  selectedKeys={[form.mode]}
                  onChange={(e) => e.target.value && setForm({ ...form, mode: e.target.value as Feature['mode'] })}
                >
                  {MODES.map((m) => (
                    <SelectItem key={m.key}>{m.label}</SelectItem>
                  ))}
                </Select>
              </div>
              <Select
                id="admin-feature-status-select"
                label="初始狀態"
                variant="bordered"
                selectedKeys={[form.status]}
                onChange={(e) => e.target.value && setForm({ ...form, status: e.target.value as Feature['status'] })}
              >
                {STATUSES.map((s) => (
                  <SelectItem key={s}>{s}</SelectItem>
                ))}
              </Select>
              <Textarea
                id="admin-feature-desc-input"
                label="服務說明(選填)"
                placeholder="簡述此服務的功能與用途,會員在方案頁可看到。"
                variant="bordered"
                minRows={2}
                value={form.description}
                onValueChange={(v) => setForm({ ...form, description: v })}
              />
              {err && (
                <p id="admin-feature-create-error" className="text-sm text-danger">
                  {err}
                </p>
              )}
            </ModalBody>
            <ModalFooter id="admin-create-feature-modal-footer">
              <Button id="admin-feature-create-cancel-btn" variant="flat" onPress={close}>
                取消
              </Button>
              <Button
                id="admin-feature-create-submit-btn"
                color="primary"
                isDisabled={!form.code.trim() || !form.name.trim()}
                isLoading={create.isPending}
                onPress={() => create.mutate()}
              >
                建立服務
              </Button>
            </ModalFooter>
          </>
        )}
      </ModalContent>
    </Modal>
  )
}
