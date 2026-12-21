import { useState } from 'react'
import { Navigate } from 'react-router-dom'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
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
  useDisclosure,
} from '@heroui/react'
import { api, apiError } from '@/lib/api'
import { useAuth } from '@/auth'
import type { AdminAgent, PermissionCatalog } from '@/lib/types'
import { PageHeader } from '@/components/ui/PageHeader'
import { QueryState } from '@/components/ui/QueryState'
import { fmtDateTime } from '@/lib/format'

function useCatalog() {
  return useQuery({
    queryKey: ['agents', 'catalog'],
    queryFn: async () => (await api.get<PermissionCatalog>('/agents/catalog')).data,
    staleTime: 5 * 60_000,
  })
}

/** 子管理員(最高管理員 owner 專屬)。建立 + 逐項指派操作權限 + 停用/啟用。 */
export default function SubAdmins() {
  const { hasRole } = useAuth()
  const qc = useQueryClient()
  const create = useDisclosure()
  const [editing, setEditing] = useState<AdminAgent | null>(null)

  const { data, isLoading, error } = useQuery({
    queryKey: ['agents'],
    queryFn: async () => (await api.get<AdminAgent[]>('/agents')).data,
    enabled: hasRole('owner'),
  })

  const status = useMutation({
    mutationFn: ({ id, status }: { id: number; status: 'active' | 'disabled' }) =>
      api.patch(`/agents/${id}/status`, { status }),
    onSuccess: () => qc.invalidateQueries({ queryKey: ['agents'] }),
  })

  // 只有最高級別管理員可視可操作。
  if (!hasRole('owner')) return <Navigate to="/" replace />

  return (
    <div>
      <PageHeader
        title="子管理員"
        subtitle="建立子管理員並逐項指派操作權限,所有操作均留稽核"
        actions={
          <Button color="primary" onPress={create.onOpen}>
            新增子管理員
          </Button>
        }
      />

      <QueryState isLoading={isLoading} error={error} empty={data?.length === 0} emptyText="尚無子管理員">
        <div className="overflow-x-auto rounded-md border border-border-soft">
          <table className="w-full min-w-[640px] text-sm">
            <thead>
              <tr className="border-b border-border text-xs uppercase text-content-muted">
                <th className="px-3 py-2 text-left">名稱</th>
                <th className="px-3 py-2 text-left">帳號</th>
                <th className="px-3 py-2 text-left">狀態</th>
                <th className="px-3 py-2 text-right">權限數</th>
                <th className="px-3 py-2 text-left">建立</th>
                <th className="px-3 py-2" />
              </tr>
            </thead>
            <tbody>
              {data?.map((a) => (
                <tr key={a.id} className="border-b border-border-soft last:border-0">
                  <td className="px-3 py-2 text-content">{a.name}</td>
                  <td className="px-3 py-2 font-mono text-xs text-accent">{a.email}</td>
                  <td className="px-3 py-2">
                    <Chip size="sm" variant="flat" color={a.status === 'active' ? 'success' : 'default'}>
                      {a.status}
                    </Chip>
                    {a.must_change_credentials && (
                      <span className="ml-2 font-mono text-[11px] text-content-faint">待設定</span>
                    )}
                  </td>
                  <td className="px-3 py-2 text-right font-mono">{a.permissions.length}</td>
                  <td className="px-3 py-2 font-mono text-xs text-content-faint">{fmtDateTime(a.created_at)}</td>
                  <td className="px-3 py-2">
                    <div className="flex justify-end gap-2">
                      <Button size="sm" variant="flat" onPress={() => setEditing(a)}>
                        權限
                      </Button>
                      {a.status === 'active' ? (
                        <Button
                          size="sm"
                          variant="flat"
                          color="danger"
                          isLoading={status.isPending}
                          onPress={() => status.mutate({ id: a.id, status: 'disabled' })}
                        >
                          停用
                        </Button>
                      ) : (
                        <Button
                          size="sm"
                          variant="flat"
                          color="success"
                          isLoading={status.isPending}
                          onPress={() => status.mutate({ id: a.id, status: 'active' })}
                        >
                          啟用
                        </Button>
                      )}
                    </div>
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      </QueryState>

      {create.isOpen && <CreateModal disc={create} onDone={() => qc.invalidateQueries({ queryKey: ['agents'] })} />}
      {editing && (
        <EditPermsModal
          agent={editing}
          onClose={() => setEditing(null)}
          onDone={() => qc.invalidateQueries({ queryKey: ['agents'] })}
        />
      )}
    </div>
  )
}

/** 權限矩陣:每模組一列,能力(view/manage)各一個勾;附範本快速套用。 */
function PermissionMatrix({
  catalog,
  selected,
  onChange,
}: {
  catalog: PermissionCatalog
  selected: Set<string>
  onChange: (next: Set<string>) => void
}) {
  const toggle = (perm: string) => {
    const next = new Set(selected)
    if (next.has(perm)) next.delete(perm)
    else next.add(perm)
    onChange(next)
  }

  return (
    <div className="space-y-4">
      <div className="flex flex-wrap items-center gap-2">
        <span className="text-xs text-content-muted">範本:</span>
        {catalog.templates.map((t) => (
          <Button key={t.key} size="sm" variant="flat" onPress={() => onChange(new Set(t.permissions))}>
            {t.label}
          </Button>
        ))}
        <Button size="sm" variant="light" color="danger" onPress={() => onChange(new Set())}>
          清空
        </Button>
      </div>

      <div className="overflow-x-auto rounded-md border border-border-soft">
        <table className="w-full text-sm">
          <thead>
            <tr className="border-b border-border text-xs uppercase text-content-muted">
              <th className="px-3 py-2 text-left">模組</th>
              <th className="px-3 py-2 text-left">能力</th>
            </tr>
          </thead>
          <tbody>
            {Object.entries(catalog.modules).map(([key, def]) => (
              <tr key={key} className="border-b border-border-soft last:border-0">
                <td className="px-3 py-2 font-medium text-content">{def.label}</td>
                <td className="px-3 py-2">
                  <div className="flex gap-4">
                    {def.abilities.map((ability) => {
                      const perm = `${key}.${ability}`
                      return (
                        <Checkbox key={perm} size="sm" isSelected={selected.has(perm)} onValueChange={() => toggle(perm)}>
                          <span className="font-mono text-xs">{catalog.ability_labels[ability] ?? ability}</span>
                        </Checkbox>
                      )
                    })}
                  </div>
                </td>
              </tr>
            ))}
          </tbody>
        </table>
      </div>
    </div>
  )
}

function CreateModal({ disc, onDone }: { disc: ReturnType<typeof useDisclosure>; onDone: () => void }) {
  const { data: catalog } = useCatalog()
  const [form, setForm] = useState({ name: '', account: '', password: '' })
  const [perms, setPerms] = useState<Set<string>>(new Set())
  const [err, setErr] = useState('')

  const create = useMutation({
    mutationFn: () => api.post('/agents', { ...form, permissions: [...perms] }),
    onSuccess: () => {
      onDone()
      disc.onClose()
    },
    onError: (e) => setErr(apiError(e, '建立失敗')),
  })

  return (
    <Modal isOpen={disc.isOpen} onOpenChange={disc.onOpenChange} size="2xl" placement="center" scrollBehavior="inside">
      <ModalContent>
        <ModalHeader className="font-display">新增子管理員</ModalHeader>
        <ModalBody className="gap-3">
          <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
            <Input label="名稱" variant="bordered" value={form.name} onValueChange={(v) => setForm({ ...form, name: v })} />
            <Input label="帳號" variant="bordered" value={form.account} onValueChange={(v) => setForm({ ...form, account: v })} />
            <Input
              label="初始密碼(≥8)"
              type="password"
              variant="bordered"
              value={form.password}
              onValueChange={(v) => setForm({ ...form, password: v })}
            />
          </div>
          <p className="text-xs text-content-faint">子管理員首次登入會被要求設定自己的帳號與密碼。</p>
          {catalog && <PermissionMatrix catalog={catalog} selected={perms} onChange={setPerms} />}
          {err && <p className="text-sm text-danger">{err}</p>}
        </ModalBody>
        <ModalFooter>
          <Button variant="flat" onPress={disc.onClose}>
            取消
          </Button>
          <Button
            color="primary"
            isLoading={create.isPending}
            isDisabled={!form.name || !form.account || form.password.length < 8}
            onPress={() => create.mutate()}
          >
            建立
          </Button>
        </ModalFooter>
      </ModalContent>
    </Modal>
  )
}

function EditPermsModal({ agent, onClose, onDone }: { agent: AdminAgent; onClose: () => void; onDone: () => void }) {
  const { data: catalog } = useCatalog()
  // state 只在掛載時從 props 取一次:這個 modal 是「開啟時才建立、關閉即銷毀」,
  // 用 effect 把 props 同步回 state 會在每次背景重抓時蓋掉使用者正在改的內容。
  const [perms, setPerms] = useState<Set<string>>(() => new Set(agent.permissions))
  const [err, setErr] = useState('')

  const save = useMutation({
    mutationFn: () => api.put(`/agents/${agent.id}/permissions`, { permissions: [...perms] }),
    onSuccess: () => {
      onDone()
      onClose()
    },
    onError: (e) => setErr(apiError(e, '儲存失敗')),
  })

  return (
    <Modal isOpen onClose={onClose} size="2xl" placement="center" scrollBehavior="inside">
      <ModalContent>
        <ModalHeader className="font-display">{agent.name} · 權限</ModalHeader>
        <ModalBody className="gap-3">
          {catalog && <PermissionMatrix catalog={catalog} selected={perms} onChange={setPerms} />}
          {err && <p className="text-sm text-danger">{err}</p>}
        </ModalBody>
        <ModalFooter>
          <Button variant="flat" onPress={onClose}>
            取消
          </Button>
          <Button color="primary" isLoading={save.isPending} onPress={() => save.mutate()}>
            儲存權限
          </Button>
        </ModalFooter>
      </ModalContent>
    </Modal>
  )
}
