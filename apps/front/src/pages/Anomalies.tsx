import { useMemo, useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Button, Select, SelectItem } from '@heroui/react'
import type { ColumnDef } from '@tanstack/react-table'
import { api } from '@/lib/api'
import type { AnomalyEvent, Paginated } from '@/lib/types'
import { PageHeader } from '@/components/ui/PageHeader'
import { QueryState } from '@/components/ui/QueryState'
import { DataTable } from '@/components/ui/DataTable'
import { Pager } from '@/components/ui/Pager'
import { StatusChip } from '@/components/ui/StatusChip'
import { fmtDateTime } from '@/lib/format'

const TYPE_LABEL: Record<string, string> = {
  spike: '用量暴衝',
  multi_ip: '多來源 IP',
  high_error: '高失敗率',
  geo: '地理異常',
}

export default function Anomalies() {
  const qc = useQueryClient()
  const [type, setType] = useState('')
  const [severity, setSeverity] = useState('')
  const [resolved, setResolved] = useState('')
  const [page, setPage] = useState(1)

  const { data, isLoading, error } = useQuery({
    queryKey: ['anomalies', type, severity, resolved, page],
    queryFn: async () =>
      (
        await api.get<Paginated<AnomalyEvent>>('/anomalies', {
          params: { type: type || undefined, severity: severity || undefined, resolved: resolved || undefined, page },
        })
      ).data,
  })

  const resolve = useMutation({
    mutationFn: (id: number) => api.post(`/anomalies/${id}/resolve`),
    onSuccess: () => qc.invalidateQueries({ queryKey: ['anomalies'] }),
  })

  const columns = useMemo<ColumnDef<AnomalyEvent>[]>(
    () => [
      { header: '時間', accessorKey: 'created_at', cell: ({ getValue }) => <span className="font-mono text-xs text-content-muted">{fmtDateTime(getValue<string>())}</span> },
      { header: '類型', accessorKey: 'type', cell: ({ getValue }) => <span className="text-sm">{TYPE_LABEL[getValue<string>()] ?? getValue<string>()}</span> },
      { header: '嚴重度', accessorKey: 'severity', cell: ({ getValue }) => <StatusChip status={getValue<string>()} /> },
      {
        header: '金鑰',
        id: 'key',
        cell: ({ row }) =>
          row.original.api_key ? (
            <span className="font-mono text-xs text-content-faint">{row.original.api_key.key_prefix}…</span>
          ) : (
            <span className="text-content-faint">—</span>
          ),
      },
      {
        header: '詳情',
        id: 'detail',
        cell: ({ row }) => (
          <span className="font-mono text-xs text-content-muted">
            {Object.entries(row.original.detail)
              .map(([k, v]) => `${k}=${String(v)}`)
              .join('  ')}
          </span>
        ),
      },
      {
        header: '狀態',
        id: 'resolved',
        cell: ({ row }) =>
          row.original.resolved_at ? (
            <span className="text-xs text-success">已解決</span>
          ) : (
            <span className="text-xs text-warning">未解決</span>
          ),
      },
      {
        header: '',
        id: 'actions',
        cell: ({ row }) =>
          row.original.resolved_at ? null : (
            <div className="flex justify-end">
              <Button size="sm" variant="flat" isLoading={resolve.isPending && resolve.variables === row.original.id} onPress={() => resolve.mutate(row.original.id)}>
                標記已解決
              </Button>
            </div>
          ),
      },
    ],
    [resolve],
  )

  return (
    <div>
      <PageHeader title="異常事件" subtitle="用量暴衝 / 多來源 IP / 高失敗率(每小時掃描)。處理完可標記已解決。" />
      <div className="mb-4 flex flex-wrap gap-3">
        <Select
          className="max-w-[10rem]"
          variant="bordered"
          placeholder="類型"
          selectedKeys={type ? [type] : []}
          onChange={(e) => {
            setType(e.target.value)
            setPage(1)
          }}
        >
          <SelectItem key="spike">用量暴衝</SelectItem>
          <SelectItem key="multi_ip">多來源 IP</SelectItem>
          <SelectItem key="high_error">高失敗率</SelectItem>
          <SelectItem key="geo">地理異常</SelectItem>
        </Select>
        <Select
          className="max-w-[10rem]"
          variant="bordered"
          placeholder="嚴重度"
          selectedKeys={severity ? [severity] : []}
          onChange={(e) => {
            setSeverity(e.target.value)
            setPage(1)
          }}
        >
          <SelectItem key="info">info</SelectItem>
          <SelectItem key="warning">warning</SelectItem>
          <SelectItem key="critical">critical</SelectItem>
        </Select>
        <Select
          className="max-w-[10rem]"
          variant="bordered"
          placeholder="狀態"
          selectedKeys={resolved ? [resolved] : []}
          onChange={(e) => {
            setResolved(e.target.value)
            setPage(1)
          }}
        >
          <SelectItem key="false">未解決</SelectItem>
          <SelectItem key="true">已解決</SelectItem>
        </Select>
      </div>
      <QueryState isLoading={isLoading} error={error} empty={data?.data.length === 0} emptyText="目前沒有異常事件">
        {data && (
          <>
            <DataTable columns={columns} data={data.data} />
            <Pager page={data.current_page} lastPage={data.last_page} total={data.total} onPage={setPage} />
          </>
        )}
      </QueryState>
    </div>
  )
}
