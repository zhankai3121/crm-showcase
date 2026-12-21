import { useMemo, useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import {
  Button,
  Chip,
  Dropdown,
  DropdownItem,
  DropdownMenu,
  DropdownTrigger,
  Input,
  Modal,
  ModalBody,
  ModalContent,
  ModalFooter,
  ModalHeader,
  Select,
  SelectItem,
} from '@heroui/react'
import type { ColumnDef } from '@tanstack/react-table'
import { api, apiError } from '@/lib/api'
import { toastApiError, toastOk } from '@/lib/toast'
import type { Invoice, Paginated } from '@/lib/types'
import { PageHeader } from '@/components/ui/PageHeader'
import { QueryState } from '@/components/ui/QueryState'
import { Pager } from '@/components/ui/Pager'
import { DataTable } from '@/components/ui/DataTable'
import { StatusChip } from '@/components/ui/StatusChip'
import { fmtDate, fmtMoney } from '@/lib/format'

const STATUSES = ['draft', 'issued', 'paid', 'void']

export default function Invoices() {
  const qc = useQueryClient()
  const [status, setStatus] = useState('')
  const [msg, setMsg] = useState('')
  const [issueFor, setIssueFor] = useState<Invoice | null>(null)
  const [refundFor, setRefundFor] = useState<Invoice | null>(null)
  const [page, setPage] = useState(1)

  const { data, isLoading, error } = useQuery({
    queryKey: ['invoices', status, page],
    queryFn: async () => (await api.get<Paginated<Invoice>>('/invoices', { params: { status: status || undefined, page } })).data,
  })

  const invalidate = () => qc.invalidateQueries({ queryKey: ['invoices'] })
  const act = useMutation({
    mutationFn: ({ id, a }: { id: number; a: 'pay' | 'void' }) => api.post(`/invoices/${id}/${a}`),
    onSuccess: invalidate,
    onError: (e) => setMsg(apiError(e)),
  })

  const columns = useMemo<ColumnDef<Invoice>[]>(
    () => [
      { header: '#', accessorKey: 'id', cell: ({ getValue }) => <span className="font-mono text-xs text-content-faint">{getValue<number>()}</span> },
      { header: '客戶', id: 'member', cell: ({ row }) => <span className="text-sm">{row.original.subscription?.member?.name ?? `訂閱 #${row.original.subscription_id}`}</span> },
      { header: '期間', id: 'period', cell: ({ row }) => <span className="font-mono text-xs text-content-muted">{fmtDate(row.original.period_start)} → {fmtDate(row.original.period_end)}</span> },
      { header: '月費', accessorKey: 'flat_amount', cell: ({ row }) => <span className="font-mono text-xs">{fmtMoney(row.original.flat_amount, row.original.currency)}</span> },
      { header: '超量', accessorKey: 'overage_amount', cell: ({ row }) => <span className="font-mono text-xs">{fmtMoney(row.original.overage_amount, row.original.currency)}</span> },
      {
        header: '合計',
        accessorKey: 'total_amount',
        cell: ({ row }) => {
          const refunded = Number(row.original.refunded_amount ?? 0)
          return (
            <div className="font-mono">
              <div className="font-semibold">{fmtMoney(row.original.total_amount, row.original.currency)}</div>
              {refunded > 0 && (
                <div id={`admin-invoice-refunded-${row.original.id}`} className="text-[11px] text-warning">
                  已退 {fmtMoney(row.original.refunded_amount ?? '0', row.original.currency)}
                </div>
              )}
            </div>
          )
        },
      },
      { header: '狀態', accessorKey: 'status', cell: ({ getValue }) => <StatusChip status={getValue<string>()} /> },
      {
        header: '發票號 / 狀態',
        accessorKey: 'einvoice_number',
        cell: ({ row }) => {
          const inv = row.original
          return (
            <div className="font-mono text-xs text-content-faint">
              <div className="flex items-center gap-1.5">
                <span>{inv.einvoice_number ?? '—'}</span>
                {inv.einvoice_status && inv.einvoice_status !== 'none' && (
                  <Chip
                    size="sm"
                    variant="flat"
                    color={
                      inv.einvoice_status === 'issued'
                        ? 'success'
                        : inv.einvoice_status === 'voided'
                          ? 'danger'
                          : 'warning'
                    }
                  >
                    {inv.einvoice_status}
                  </Chip>
                )}
              </div>
              {inv.einvoice_allowance_number && (
                <div className="mt-0.5 text-[11px] text-warning">折讓:{inv.einvoice_allowance_number}</div>
              )}
            </div>
          )
        },
      },
      {
        header: '',
        id: 'actions',
        cell: ({ row }) => {
          const inv = row.original
          const canRefund = inv.status === 'paid' && Number(inv.refunded_amount ?? 0) < Number(inv.total_amount)
          return (
            <div className="flex justify-end">
              <Dropdown>
                <DropdownTrigger>
                  <Button id={`admin-invoice-action-btn-${inv.id}`} size="sm" variant="flat">
                    處理
                  </Button>
                </DropdownTrigger>
                <DropdownMenu
                  aria-label="invoice-actions"
                  disabledKeys={[
                    ...(inv.status === 'draft' ? [] : ['issue']),
                    ...(inv.status === 'paid' || inv.status === 'void' ? ['pay'] : []),
                    ...(canRefund ? [] : ['refund']),
                    ...(inv.status === 'paid' || inv.status === 'void' ? ['void'] : []),
                  ]}
                  onAction={(key) => {
                    if (key === 'issue') setIssueFor(inv)
                    else if (key === 'refund') setRefundFor(inv)
                    else act.mutate({ id: inv.id, a: key as 'pay' | 'void' })
                  }}
                >
                  <DropdownItem key="issue">開立</DropdownItem>
                  <DropdownItem key="pay">標記已付</DropdownItem>
                  <DropdownItem key="refund" className="text-warning" color="warning">
                    退款 / 發票作廢折讓
                  </DropdownItem>
                  <DropdownItem key="void" className="text-danger" color="danger">
                    作廢
                  </DropdownItem>
                </DropdownMenu>
              </Dropdown>
            </div>
          )
        },
      },
    ],
    [act],
  )

  return (
    <div>
      <PageHeader title="帳單 / 發票" subtitle="每期 月費 + 超量 + 合計" />
      {msg && <div className="mb-4 rounded-md border border-border-soft bg-bg-elevated p-3 text-sm text-danger">{msg}</div>}
      <div className="mb-4 flex gap-3">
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
            <DataTable columns={columns} data={data.data} />
            <Pager page={data.current_page} lastPage={data.last_page} total={data.total} onPage={setPage} />
          </>
        )}
      </QueryState>

      {issueFor && <IssueInvoiceModal invoice={issueFor} onClose={() => setIssueFor(null)} onDone={invalidate} />}
      {refundFor && <RefundInvoiceModal invoice={refundFor} onClose={() => setRefundFor(null)} onDone={invalidate} />}
    </div>
  )
}

function RefundInvoiceModal({ invoice, onClose, onDone }: { invoice: Invoice; onClose: () => void; onDone: () => void }) {
  const remaining = Math.max(0, Number(invoice.total_amount) - Number(invoice.refunded_amount ?? 0))
  const [amount, setAmount] = useState('')
  const [reason, setReason] = useState('')

  const refund = useMutation({
    mutationFn: () =>
      api.post<Invoice>(`/invoices/${invoice.id}/refund`, {
        amount: amount.trim() === '' ? null : Number(amount),
        reason: reason.trim(),
      }),
    onSuccess: (res) => {
      onDone()
      const einv =
        res.data.einvoice_status === 'voided'
          ? '原發票已作廢'
          : res.data.einvoice_allowance_number
            ? `已開立折讓單 ${res.data.einvoice_allowance_number}`
            : undefined
      toastOk(`帳單 #${invoice.id} 退款完成`, einv)
      onClose()
    },
    onError: (e) => toastApiError('退款失敗', e),
  })

  return (
    <Modal id="admin-refund-invoice-modal" isOpen onClose={onClose} placement="center">
      <ModalContent id="admin-refund-invoice-content">
        <ModalHeader id="admin-refund-invoice-header" className="font-display">
          退款與發票作廢 / 折讓 · 帳單 #{invoice.id}
        </ModalHeader>
        <ModalBody id="admin-refund-invoice-body" className="gap-3 text-sm">
          <p className="text-content-muted">
            帳單總額 <span className="font-mono text-content">{fmtMoney(invoice.total_amount, invoice.currency)}</span>
            ,目前可退餘額{' '}
            <span id="admin-refund-remaining" className="font-mono font-semibold text-warning">
              {fmtMoney(remaining.toFixed(2), invoice.currency)}
            </span>
            。一次全額退款會將原電子發票作廢;部分退款則自動開立假折讓單(AL)。
          </p>
          <Input
            id="admin-refund-amount-input"
            label="退款金額(留空 = 全額退完剩餘款)"
            type="number"
            variant="bordered"
            placeholder={remaining.toFixed(2)}
            value={amount}
            onValueChange={setAmount}
          />
          <Input
            id="admin-refund-reason-input"
            label="退款原因"
            variant="bordered"
            placeholder="例如 客戶申請七日內退費 / 計費調整"
            value={reason}
            onValueChange={setReason}
          />
        </ModalBody>
        <ModalFooter id="admin-refund-invoice-footer">
          <Button id="admin-refund-cancel-btn" variant="flat" onPress={onClose}>
            取消
          </Button>
          <Button
            id="admin-refund-submit-btn"
            color="warning"
            isDisabled={!reason.trim()}
            isLoading={refund.isPending}
            onPress={() => refund.mutate()}
          >
            確認退款
          </Button>
        </ModalFooter>
      </ModalContent>
    </Modal>
  )
}

function IssueInvoiceModal({ invoice, onClose, onDone }: { invoice: Invoice; onClose: () => void; onDone: () => void }) {
  const [einvoice, setEinvoice] = useState('')
  const issue = useMutation({
    mutationFn: () => api.post(`/invoices/${invoice.id}/issue`, { einvoice_number: einvoice || undefined }),
    onSuccess: () => {
      onDone()
      onClose()
    },
  })
  return (
    <Modal isOpen onClose={onClose} placement="center">
      <ModalContent>
        <ModalHeader className="font-display">開立帳單 #{invoice.id}</ModalHeader>
        <ModalBody>
          <Input label="電子發票號碼(選填)" variant="bordered" value={einvoice} onValueChange={setEinvoice} />
        </ModalBody>
        <ModalFooter>
          <Button variant="flat" onPress={onClose}>
            取消
          </Button>
          <Button color="primary" isLoading={issue.isPending} onPress={() => issue.mutate()}>
            開立
          </Button>
        </ModalFooter>
      </ModalContent>
    </Modal>
  )
}
