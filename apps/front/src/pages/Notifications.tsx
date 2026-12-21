import { useMemo, useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { Input, Modal, ModalBody, ModalContent, ModalHeader, Select, SelectItem } from '@heroui/react'
import type { ColumnDef } from '@tanstack/react-table'
import { api } from '@/lib/api'
import type { NotificationLog, Paginated } from '@/lib/types'
import { PageHeader } from '@/components/ui/PageHeader'
import { QueryState } from '@/components/ui/QueryState'
import { DataTable } from '@/components/ui/DataTable'
import { Pager } from '@/components/ui/Pager'
import { StatusChip } from '@/components/ui/StatusChip'
import { fmtDateTime } from '@/lib/format'

export default function Notifications() {
  const [event, setEvent] = useState('')
  const [status, setStatus] = useState('')
  const [selected, setSelected] = useState<NotificationLog | null>(null)
  const [page, setPage] = useState(1)

  const { data, isLoading, error } = useQuery({
    queryKey: ['notification-logs', event, status, page],
    queryFn: async () =>
      (
        await api.get<Paginated<NotificationLog>>('/notification-logs', {
          params: { event: event || undefined, status: status || undefined, page },
        })
      ).data,
  })

  const columns = useMemo<ColumnDef<NotificationLog>[]>(
    () => [
      { header: '時間', accessorKey: 'created_at', cell: ({ getValue }) => <span className="font-mono text-xs text-content-muted">{fmtDateTime(getValue<string>())}</span> },
      { header: '事件', accessorKey: 'event', cell: ({ getValue }) => <span className="font-mono text-xs text-accent">{getValue<string>()}</span> },
      {
        header: '收件人',
        id: 'to',
        cell: ({ row }) => (
          <span className="text-sm">
            {row.original.member?.name ?? <span className="text-content-faint">—</span>}
            <span className="ml-2 font-mono text-xs text-content-faint">{row.original.email}</span>
          </span>
        ),
      },
      { header: '主旨', accessorKey: 'subject', cell: ({ getValue }) => <span className="text-sm text-content-muted">{getValue<string>()}</span> },
      { header: '狀態', accessorKey: 'status', cell: ({ getValue }) => <StatusChip status={getValue<string>()} /> },
    ],
    [],
  )

  return (
    <div>
      <PageHeader title="發信紀錄" subtitle="寄給會員的通知(帳單 / 催繳 / 密碼 / 金鑰)。點一列看內容。" />
      <div className="mb-4 flex flex-wrap gap-3">
        <Input
          className="max-w-xs"
          variant="bordered"
          placeholder="篩選事件(如 invoice)"
          value={event}
          onValueChange={(v) => {
            setEvent(v)
            setPage(1)
          }}
          isClearable
        />
        <Select
          className="max-w-[10rem]"
          variant="bordered"
          placeholder="狀態"
          selectedKeys={status ? [status] : []}
          onChange={(e) => {
            setStatus(e.target.value)
            setPage(1)
          }}
        >
          <SelectItem key="sent">sent</SelectItem>
          <SelectItem key="failed">failed</SelectItem>
        </Select>
      </div>
      <QueryState isLoading={isLoading} error={error} empty={data?.data.length === 0}>
        {data && (
          <>
            <DataTable columns={columns} data={data.data} onRowClick={setSelected} />
            <Pager page={data.current_page} lastPage={data.last_page} total={data.total} onPage={setPage} />
          </>
        )}
      </QueryState>

      <Detail log={selected} onClose={() => setSelected(null)} />
    </div>
  )
}

function Detail({ log, onClose }: { log: NotificationLog | null; onClose: () => void }) {
  return (
    <Modal isOpen={!!log} onClose={onClose} placement="center" size="lg" scrollBehavior="inside">
      <ModalContent>
        {log && (
          <>
            <ModalHeader className="flex flex-col gap-1">
              <span className="text-sm text-content">{log.subject}</span>
              <span className="font-mono text-xs font-normal text-content-faint">
                {log.event} · {fmtDateTime(log.created_at)} · {log.email}
              </span>
            </ModalHeader>
            <ModalBody className="space-y-4 pb-6">
              <div className="flex items-center gap-2 text-sm">
                <StatusChip status={log.status} />
                {log.sent_at && <span className="font-mono text-xs text-content-faint">寄出:{fmtDateTime(log.sent_at)}</span>}
              </div>
              {log.error && (
                <div className="rounded-md border border-danger/30 bg-danger/5 p-3 font-mono text-xs text-danger">{log.error}</div>
              )}
              {log.meta && (
                <pre className="overflow-x-auto rounded-md border border-border-soft bg-bg-elevated p-3 font-mono text-xs text-content-muted">
                  {JSON.stringify(log.meta, null, 2)}
                </pre>
              )}
            </ModalBody>
          </>
        )}
      </ModalContent>
    </Modal>
  )
}
