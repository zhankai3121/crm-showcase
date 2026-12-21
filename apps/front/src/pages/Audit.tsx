import { useMemo, useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { Input, Modal, ModalBody, ModalContent, ModalHeader } from '@heroui/react'
import type { ColumnDef } from '@tanstack/react-table'
import { api } from '@/lib/api'
import type { AuditLog, Paginated } from '@/lib/types'
import { PageHeader } from '@/components/ui/PageHeader'
import { QueryState } from '@/components/ui/QueryState'
import { DataTable } from '@/components/ui/DataTable'
import { Pager } from '@/components/ui/Pager'
import { fmtDateTime } from '@/lib/format'

export default function Audit() {
  const [action, setAction] = useState('')
  const [selected, setSelected] = useState<AuditLog | null>(null)
  // 稽核紀錄最需要翻頁:只看得到最新 20 筆的稽核等於沒有稽核。
  const [page, setPage] = useState(1)

  const { data, isLoading, error } = useQuery({
    queryKey: ['audit', action, page],
    queryFn: async () => (await api.get<Paginated<AuditLog>>('/audit-logs', { params: { action: action || undefined, page } })).data,
  })

  const columns = useMemo<ColumnDef<AuditLog>[]>(
    () => [
      { header: '時間', accessorKey: 'created_at', cell: ({ getValue }) => <span className="font-mono text-xs text-content-muted">{fmtDateTime(getValue<string>())}</span> },
      { header: '動作', accessorKey: 'action', cell: ({ getValue }) => <span className="font-mono text-xs text-accent">{getValue<string>()}</span> },
      { header: '操作者', id: 'actor', cell: ({ row }) => <span className="text-sm">{row.original.actor?.name ?? <span className="text-content-faint">系統</span>}</span> },
      {
        header: '目標',
        id: 'target',
        cell: ({ row }) =>
          row.original.target_type ? (
            <span className="font-mono text-xs text-content-faint">
              {row.original.target_type.split('\\').pop()}#{row.original.target_id}
            </span>
          ) : (
            <span className="text-content-faint">—</span>
          ),
      },
      {
        header: '變更詳情',
        id: 'changes',
        cell: ({ row }) => {
          const n = row.original.changes ? Object.keys(row.original.changes.new ?? {}).length : 0
          return n > 0 ? (
            <span className="rounded bg-surface-2 px-2 py-0.5 font-mono text-xs text-content-muted">{n} 欄變更 · 看詳情</span>
          ) : (
            <span className="text-xs text-content-faint">看詳情</span>
          )
        },
      },
    ],
    [],
  )

  return (
    <div>
      <PageHeader title="操作稽核" subtitle="管理員動作紀錄(牽涉金流,可追)。點一列看變更詳情。" />
      <div className="mb-4 flex gap-3">
        <Input
          className="max-w-xs"
          variant="bordered"
          placeholder="篩選動作(如 subscription)"
          value={action}
          onValueChange={(v) => {
            setAction(v)
            setPage(1)
          }}
          isClearable
        />
      </div>
      <QueryState isLoading={isLoading} error={error} empty={data?.data.length === 0}>
        {data && (
          <>
            <DataTable columns={columns} data={data.data} onRowClick={setSelected} />
            <Pager page={data.current_page} lastPage={data.last_page} total={data.total} onPage={setPage} />
          </>
        )}
      </QueryState>

      <AuditDetail log={selected} onClose={() => setSelected(null)} />
    </div>
  )
}

/* ------------------------------ 變更詳情 ------------------------------ */

function fmtValue(v: unknown): string {
  if (v === null || v === undefined || v === '') return '—'
  if (typeof v === 'object') return JSON.stringify(v)
  return String(v)
}

function AuditDetail({ log, onClose }: { log: AuditLog | null; onClose: () => void }) {
  const changedKeys = log?.changes ? Object.keys(log.changes.new ?? {}) : []

  return (
    <Modal isOpen={!!log} onClose={onClose} placement="center" size="2xl" scrollBehavior="inside">
      <ModalContent>
        {log && (
          <>
            <ModalHeader className="flex flex-col gap-1">
              <span className="font-mono text-sm text-accent">{log.action}</span>
              <span className="font-mono text-xs font-normal text-content-faint">
                {fmtDateTime(log.created_at)} · {log.actor?.name ?? '系統'}
                {log.target_type && ` · ${log.target_type.split('\\').pop()}#${log.target_id}`}
              </span>
            </ModalHeader>
            <ModalBody className="space-y-4 pb-6">
              {changedKeys.length > 0 ? (
                <div className="overflow-hidden rounded-lg border border-border">
                  <table className="w-full text-sm">
                    <thead>
                      <tr className="border-b border-border bg-surface-2 text-xs uppercase tracking-wide text-content-muted">
                        <th className="px-3 py-2 text-left">欄位</th>
                        <th className="px-3 py-2 text-left">變更前</th>
                        <th className="px-3 py-2 text-left">變更後</th>
                      </tr>
                    </thead>
                    <tbody>
                      {changedKeys.map((k) => (
                        <tr key={k} className="border-b border-border-soft last:border-0">
                          <td className="px-3 py-2 font-mono text-xs text-content">{k}</td>
                          <td className="px-3 py-2 font-mono text-xs text-danger/80">{fmtValue(log.changes?.old?.[k])}</td>
                          <td className="px-3 py-2 font-mono text-xs text-success">{fmtValue(log.changes?.new?.[k])}</td>
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>
              ) : (
                <p className="text-sm text-content-faint">此動作無欄位變更明細。</p>
              )}

              {log.meta && (
                <div>
                  <div className="mb-1 text-xs font-semibold uppercase tracking-wide text-content-muted">其他資訊</div>
                  <pre className="overflow-x-auto rounded-md border border-border-soft bg-bg-elevated p-3 font-mono text-xs text-content-muted">
                    {JSON.stringify(log.meta, null, 2)}
                  </pre>
                </div>
              )}

              <div className="font-mono text-xs text-content-faint">
                {log.ip_address && <div>IP:{log.ip_address}</div>}
                {log.user_agent && <div className="truncate">UA:{log.user_agent}</div>}
              </div>
            </ModalBody>
          </>
        )}
      </ModalContent>
    </Modal>
  )
}
