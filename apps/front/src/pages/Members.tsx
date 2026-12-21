import { useMemo, useState } from 'react'
import { useNavigate } from 'react-router-dom'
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
  useDisclosure,
} from '@heroui/react'
import type { ColumnDef } from '@tanstack/react-table'
import { useForm } from 'react-hook-form'
import { zodResolver } from '@hookform/resolvers/zod'
import { z } from 'zod'
import { api, apiError } from '@/lib/api'
import type { Member, Paginated } from '@/lib/types'
import { PageHeader } from '@/components/ui/PageHeader'
import { QueryState } from '@/components/ui/QueryState'
import { Pager } from '@/components/ui/Pager'
import { DataTable } from '@/components/ui/DataTable'
import { StatusChip } from '@/components/ui/StatusChip'
import { fmtDate } from '@/lib/format'

const STATUSES = ['lead', 'active', 'suspended', 'churned'] as const

const schema = z.object({
  name: z.string().min(1, '必填'),
  email: z.string().email('email 格式錯誤'),
  company: z.string().optional(),
  invoice_type: z.enum(['b2c', 'b2b']),
  tax_id: z.string().optional(),
  tags: z.string().optional(),
})
type FormVals = z.infer<typeof schema>

export default function Members() {
  const navigate = useNavigate()
  const qc = useQueryClient()
  const [q, setQ] = useState('')
  const [status, setStatus] = useState('')
  // 換篩選條件就回第 1 頁:留在第 5 頁看另一組條件的結果只會讓人以為「沒資料」。
  const [page, setPage] = useState(1)
  const { isOpen, onOpen, onOpenChange, onClose } = useDisclosure()

  const { data, isLoading, error } = useQuery({
    queryKey: ['members', q, status, page],
    queryFn: async () =>
      (await api.get<Paginated<Member>>('/members', { params: { q: q || undefined, status: status || undefined, page } })).data,
  })

  const columns = useMemo<ColumnDef<Member>[]>(
    () => [
      {
        header: '客戶',
        accessorKey: 'name',
        cell: ({ row }) => (
          <div>
            <div className="font-medium text-content">{row.original.name}</div>
            {row.original.company && <div className="text-xs text-content-faint">{row.original.company}</div>}
          </div>
        ),
      },
      { header: 'Email', accessorKey: 'email', cell: ({ getValue }) => <span className="font-mono text-xs">{getValue<string>()}</span> },
      { header: '狀態', accessorKey: 'status', cell: ({ getValue }) => <StatusChip status={getValue<string>()} /> },
      { header: '訂閱', accessorKey: 'subscriptions_count', cell: ({ getValue }) => <span className="font-mono">{getValue<number>() ?? 0}</span> },
      { header: '建立', accessorKey: 'created_at', cell: ({ getValue }) => <span className="text-xs text-content-muted">{fmtDate(getValue<string>())}</span> },
    ],
    [],
  )

  const {
    register,
    handleSubmit,
    reset,
    setError: setFormError,
    formState: { errors, isSubmitting },
  } = useForm<FormVals>({ resolver: zodResolver(schema), defaultValues: { invoice_type: 'b2c' } })

  const create = useMutation({
    mutationFn: (vals: FormVals) =>
      api.post('/members', {
        ...vals,
        tags: vals.tags ? vals.tags.split(',').map((t) => t.trim()).filter(Boolean) : [],
      }),
    onSuccess: () => {
      qc.invalidateQueries({ queryKey: ['members'] })
      reset({ invoice_type: 'b2c' })
      onClose()
    },
    onError: (err) => setFormError('root', { message: apiError(err, '建立失敗') }),
  })

  return (
    <div>
      <PageHeader
        title="客戶"
        subtitle="會員 / 訂閱戶"
        actions={
          <Button color="primary" onPress={onOpen}>
            新增客戶
          </Button>
        }
      />

      <div className="mb-4 flex flex-wrap gap-3">
        <Input
          className="max-w-xs"
          variant="bordered"
          placeholder="搜尋 名稱 / email / 公司"
          value={q}
          onValueChange={(v) => {
            setQ(v)
            setPage(1)
          }}
          isClearable
        />
        <Select
          className="max-w-[12rem]"
          variant="bordered"
          placeholder="所有狀態"
          selectedKeys={status ? [status] : []}
          onChange={(e) => {
            setStatus(e.target.value)
            setPage(1)
          }}
        >
          {STATUSES.map((s) => (
            <SelectItem key={s}>{s}</SelectItem>
          ))}
        </Select>
      </div>

      <QueryState isLoading={isLoading} error={error} empty={data?.data.length === 0}>
        {data && (
          <>
            <DataTable columns={columns} data={data.data} onRowClick={(m) => navigate(`/members/${m.id}`)} />
            <Pager page={data.current_page} lastPage={data.last_page} total={data.total} onPage={setPage} />
          </>
        )}
      </QueryState>

      <Modal isOpen={isOpen} onOpenChange={onOpenChange} placement="center">
        <ModalContent>
          {(close) => (
            <form onSubmit={handleSubmit((v) => create.mutate(v))}>
              <ModalHeader className="font-display">新增客戶</ModalHeader>
              <ModalBody className="gap-3">
                <Input label="名稱" variant="bordered" isInvalid={!!errors.name} errorMessage={errors.name?.message} {...register('name')} />
                <Input label="Email" variant="bordered" isInvalid={!!errors.email} errorMessage={errors.email?.message} {...register('email')} />
                <Input label="公司" variant="bordered" {...register('company')} />
                <Select label="發票類型" variant="bordered" defaultSelectedKeys={['b2c']} {...register('invoice_type')}>
                  <SelectItem key="b2c">b2c</SelectItem>
                  <SelectItem key="b2b">b2b</SelectItem>
                </Select>
                <Input label="統一編號(B2B)" variant="bordered" {...register('tax_id')} />
                <Input label="標籤(逗號分隔)" variant="bordered" {...register('tags')} />
                {errors.root && <p className="text-sm text-danger">{errors.root.message}</p>}
              </ModalBody>
              <ModalFooter>
                <Button variant="flat" onPress={close}>
                  取消
                </Button>
                <Button color="primary" type="submit" isLoading={isSubmitting || create.isPending}>
                  建立
                </Button>
              </ModalFooter>
            </form>
          )}
        </ModalContent>
      </Modal>
    </div>
  )
}
