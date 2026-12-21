import { useCallback, useMemo, useState, type ReactNode } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import {
  Button,
  Checkbox,
  Dropdown,
  DropdownItem,
  DropdownMenu,
  DropdownTrigger,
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
import { api, apiError } from '@/lib/api'
import { toastApiError, toastFail, toastOk } from '@/lib/toast'
import { useConfirm } from '@/components/ui/ConfirmDialog'
import type { Member, MockPaymentStatus, Paginated, Plan, Subscription } from '@/lib/types'
import { MockPaymentModal } from '@/components/MockPaymentModal'
import { PageHeader } from '@/components/ui/PageHeader'
import { QueryState } from '@/components/ui/QueryState'
import { DataTable } from '@/components/ui/DataTable'
import { Pager } from '@/components/ui/Pager'
import { StatusChip } from '@/components/ui/StatusChip'
import { fmtDate } from '@/lib/format'

/*
 * 每個動作一組:標題、成功訊息、要不要二次確認、要不要逐字輸入。
 * 「這個動作會造成什麼」寫在 body 裡——確認框的價值在於說清楚後果,不是多按一次。
 */
const ACTIONS: Record<
  string,
  { title: string; done: string; confirm: boolean; phrase?: boolean; body: (s: Subscription) => ReactNode }
> = {
  suspend: {
    title: '暫停訂閱',
    done: '已暫停',
    confirm: true,
    body: (s) => (
      <>
        「{s.member?.name ?? `#${s.member_id}`}」的 API 呼叫會<strong>立刻</strong>開始被拒絕(402/403)。
        之後可以用「恢復」復原。
      </>
    ),
  },
  cancel: {
    title: '取消訂閱',
    done: '已取消',
    confirm: true,
    phrase: true,
    body: (s) => (
      <>
        「{s.member?.name ?? `#${s.member_id}`}」的這筆訂閱取消後<strong>無法恢復</strong>,
        客戶要重新建立訂閱才能再使用;本期未結算的用量不會自動開帳單。
      </>
    ),
  },
  resume: { title: '恢復訂閱', done: '已恢復', confirm: false, body: () => null },
}

export default function Subscriptions() {
  const qc = useQueryClient()
  const create = useDisclosure()
  const { confirm, dialog } = useConfirm()
  const [changePlanFor, setChangePlanFor] = useState<Subscription | null>(null)
  const [closeFor, setCloseFor] = useState<Subscription | null>(null)
  const [simulateFor, setSimulateFor] = useState<Subscription | null>(null)
  const [page, setPage] = useState(1)

  const { data: mockStatus } = useQuery({
    queryKey: ['mock-payment', 'status'],
    queryFn: async () => (await api.get<MockPaymentStatus>('/mock-payment/status')).data,
  })
  const mockEnabled = mockStatus?.enabled ?? false

  const { data, isLoading, error } = useQuery({
    queryKey: ['subscriptions', page],
    queryFn: async () => (await api.get<Paginated<Subscription>>('/subscriptions', { params: { page } })).data,
  })

  const invalidate = () => qc.invalidateQueries({ queryKey: ['subscriptions'] })

  const action = useMutation({
    mutationFn: ({ id, act }: { id: number; act: string }) => api.post(`/subscriptions/${id}/${act}`, {}),
    onSuccess: (_r, v) => {
      invalidate()
      toastOk(ACTIONS[v.act]?.done ?? '已更新')
    },
    onError: (e) => toastApiError('操作失敗', e),
  })

  /*
   * 影響大的操作要先讓人看到後果再按下去(不可逆的用 phrase 逐字確認)。
   * 恢復(resume)是唯一「做錯了再按一次就好」的動作 → 不擋。
   */
  const run = useCallback(async (sub: Subscription, act: string) => {
    const meta = ACTIONS[act]
    if (meta?.confirm) {
      const ok = await confirm({
        title: meta.title,
        body: meta.body(sub),
        phrase: meta.phrase ? String(sub.member?.name ?? sub.id) : undefined,
        confirmLabel: meta.title,
      })
      if (!ok) return
    }
    action.mutate({ id: sub.id, act })
  }, [confirm, action])

  const columns = useMemo<ColumnDef<Subscription>[]>(
    () => [
      { header: '#', accessorKey: 'id', cell: ({ getValue }) => <span className="font-mono text-xs text-content-faint">{getValue<number>()}</span> },
      { header: '客戶', id: 'member', cell: ({ row }) => <span>{row.original.member?.name ?? `#${row.original.member_id}`}</span> },
      {
        header: '方案',
        id: 'plan',
        cell: ({ row }) => (
          <div>
            <span className="font-mono text-accent">{row.original.plan?.code ?? row.original.plan_id}</span>
            {row.original.scheduled_plan && (
              <div className="font-mono text-[11px] text-content-faint">
                下期 → {row.original.scheduled_plan.code}
              </div>
            )}
          </div>
        ),
      },
      {
        header: '金流',
        accessorKey: 'gateway',
        cell: ({ row }) => (
          <div className="font-mono text-xs text-content-muted">
            <div>{row.original.gateway}</div>
            {row.original.card_last4 && (
              <div className="text-[11px] text-content-faint">•••• {row.original.card_last4}</div>
            )}
          </div>
        ),
      },
      {
        header: '狀態',
        accessorKey: 'status',
        cell: ({ row }) => (
          <div className="flex flex-wrap items-center gap-1">
            <StatusChip status={row.original.status} />
            {row.original.cancel_at_period_end && (
              <span className="font-mono text-[11px] text-warning">期末終止</span>
            )}
          </div>
        ),
      },
      {
        header: '本期',
        id: 'period',
        cell: ({ row }) => (
          <span className="font-mono text-xs text-content-muted">
            {fmtDate(row.original.current_period_start)} → {fmtDate(row.original.current_period_end)}
          </span>
        ),
      },
      {
        header: '',
        id: 'actions',
        cell: ({ row }) => (
          <div className="flex justify-end">
            <Dropdown>
              <DropdownTrigger>
                <Button size="sm" variant="flat">
                  管理
                </Button>
              </DropdownTrigger>
              <DropdownMenu
                aria-label="actions"
                disabledKeys={mockEnabled ? [] : ['mock-simulate']}
                onAction={(key) => {
                  if (key === 'change') setChangePlanFor(row.original)
                  else if (key === 'close-period') setCloseFor(row.original)
                  else if (key === 'mock-simulate') setSimulateFor(row.original)
                  else void run(row.original, String(key))
                }}
              >
                <DropdownItem key="change">換方案</DropdownItem>
                <DropdownItem key="close-period">關帳(本期)</DropdownItem>
                <DropdownItem key="mock-simulate" className={mockEnabled ? 'text-warning' : 'hidden'}>
                  金流模擬(沙盒)
                </DropdownItem>
                <DropdownItem key="suspend">暫停</DropdownItem>
                <DropdownItem key="resume">恢復</DropdownItem>
                <DropdownItem key="cancel" className="text-danger" color="danger">
                  取消
                </DropdownItem>
              </DropdownMenu>
            </Dropdown>
          </div>
        ),
      },
    ],
    [run, mockEnabled],
  )

  return (
    <div>
      <PageHeader
        title="訂閱"
        actions={
          <Button color="primary" onPress={create.onOpen}>
            新增訂閱
          </Button>
        }
      />
      <QueryState isLoading={isLoading} error={error} empty={data?.data.length === 0}>
        {data && (
          <>
            <DataTable columns={columns} data={data.data} />
            <Pager page={data.current_page} lastPage={data.last_page} total={data.total} onPage={setPage} />
          </>
        )}
      </QueryState>

      <CreateSubModal disc={create} mockEnabled={mockEnabled} onDone={invalidate} />
      {closeFor && <ClosePeriodModal sub={closeFor} onClose={() => setCloseFor(null)} onDone={invalidate} />}
      {changePlanFor && <ChangePlanModal sub={changePlanFor} onClose={() => setChangePlanFor(null)} onDone={invalidate} />}
      {simulateFor && <MockPaymentModal sub={simulateFor} onClose={() => setSimulateFor(null)} onDone={invalidate} />}
      {dialog}
    </div>
  )
}

function CreateSubModal({
  disc,
  mockEnabled,
  onDone,
}: {
  disc: ReturnType<typeof useDisclosure>
  mockEnabled: boolean
  onDone: () => void
}) {
  const [memberId, setMemberId] = useState('')
  const [planId, setPlanId] = useState('')
  const [gateway, setGateway] = useState<'manual' | 'mock'>('manual')
  const [err, setErr] = useState('')
  // 下拉要一次看到足夠多的客戶(後端 per_page 上限 100);超過就得用搜尋式選單,那不在本輪。
  const { data: members } = useQuery({
    queryKey: ['members', 'options'],
    queryFn: async () => (await api.get<Paginated<Member>>('/members', { params: { per_page: 100 } })).data,
  })
  const { data: plans } = useQuery({ queryKey: ['plans'], queryFn: async () => (await api.get<Plan[]>('/plans')).data })

  const create = useMutation({
    mutationFn: () => api.post('/subscriptions', { member_id: Number(memberId), plan_id: Number(planId), gateway }),
    onSuccess: () => {
      onDone()
      setMemberId('')
      setPlanId('')
      setGateway('manual')
      disc.onClose()
    },
    onError: (e) => setErr(apiError(e, '建立失敗')),
  })

  return (
    <Modal isOpen={disc.isOpen} onOpenChange={disc.onOpenChange} placement="center">
      <ModalContent>
        {(close) => (
          <>
            <ModalHeader className="font-display">新增訂閱</ModalHeader>
            <ModalBody className="gap-3">
              <Select label="客戶" variant="bordered" selectedKeys={memberId ? [memberId] : []} onChange={(e) => setMemberId(e.target.value)}>
                {(members?.data ?? []).map((m) => (
                  <SelectItem key={String(m.id)}>{`${m.name} (${m.email})`}</SelectItem>
                ))}
              </Select>
              {members && members.total > members.data.length && (
                <p className="text-xs text-content-faint">
                  共 {members.total} 個客戶,這裡只列出前 {members.data.length} 個;找不到的話請先從客戶頁確認。
                </p>
              )}
              <Select label="方案" variant="bordered" selectedKeys={planId ? [planId] : []} onChange={(e) => setPlanId(e.target.value)}>
                {(plans ?? []).filter((p) => p.status === 'active').map((p) => (
                  <SelectItem key={String(p.id)}>{`${p.name} (${p.code})`}</SelectItem>
                ))}
              </Select>
              {mockEnabled && (
                <Select
                  id="admin-create-sub-gateway-select"
                  label="金流閘道"
                  variant="bordered"
                  selectedKeys={[gateway]}
                  onChange={(e) => setGateway((e.target.value as 'manual' | 'mock') || 'manual')}
                >
                  <SelectItem key="manual">manual(人工結算)</SelectItem>
                  <SelectItem key="mock">mock(假金流定期定額)</SelectItem>
                </Select>
              )}
              {err && <p className="text-sm text-danger">{err}</p>}
            </ModalBody>
            <ModalFooter>
              <Button variant="flat" onPress={close}>
                取消
              </Button>
              <Button color="primary" isDisabled={!memberId || !planId} isLoading={create.isPending} onPress={() => create.mutate()}>
                建立
              </Button>
            </ModalFooter>
          </>
        )}
      </ModalContent>
    </Modal>
  )
}

/*
 * 關帳。刻意**預設不帶 force**:後端有「未到期不關帳」的守衛,專門防手動重複點擊把下一期
 * 也關掉(= 重複收一次月費)。前端固定送 force 等於那道守衛不存在(P2-1)。
 * 要提前結算時才勾「強制」——它不是 unchecked 的預設值,是一個刻意的決定。
 */
function ClosePeriodModal({ sub, onClose, onDone }: { sub: Subscription; onClose: () => void; onDone: () => void }) {
  const [force, setForce] = useState(false)

  const close = useMutation({
    mutationFn: () =>
      api.post<{ closed: boolean; converted: boolean; reason: string | null }>(`/subscriptions/${sub.id}/close-period`, { force }),
    onSuccess: ({ data }) => {
      onDone()

      // 試用中的訂閱:關帳 = 轉為正式訂閱,不開試用期帳單(試用期用量不計費)。
      if (data.converted) {
        toastOk('試用已轉為正式訂閱', '試用期不開帳單;自本期起依方案計費。')
        onClose()

        return
      }

      if (data.closed) {
        toastOk('已關帳', '本期用量已結算,帳單頁可以看到新開的帳單(草稿,開立後才會進入催繳)。')
        onClose()

        return
      }

      // 沒關成:留在對話框裡,讓人直接勾「強制」再送一次。
      if (data.reason === 'period_not_ended') {
        toastFail('本期尚未到期,未關帳', '如要提前結算,請勾選「提前關帳(強制)」後再送出。')

        return
      }

      toastFail('沒有開出新帳單', data.reason === 'already_closed' ? '本期已經關過帳了。' : (data.reason ?? undefined))
      onClose()
    },
    onError: (e) => toastApiError('關帳失敗', e),
  })

  return (
    <Modal isOpen onClose={onClose} placement="center">
      <ModalContent>
        <ModalHeader className="font-display">關帳(本期)· 訂閱 #{sub.id}</ModalHeader>
        <ModalBody className="gap-3 text-sm text-content-muted">
          {sub.status === 'trialing' ? (
            <p>
              「{sub.member?.name ?? `#${sub.member_id}`}」目前是<strong>試用中</strong>:關帳會把它轉為正式訂閱,
              <strong>不開試用期帳單</strong>(試用期用量不計費),並從現在起算下一期。
            </p>
          ) : (
            <p>
              會結算「{sub.member?.name ?? `#${sub.member_id}`}」本期({fmtDate(sub.current_period_start)} →{' '}
              {fmtDate(sub.current_period_end)})的用量並開立帳單,同時把週期推進到下一期。
              <strong>帳單開出去就收不回來</strong>。
            </p>
          )}
          <Checkbox isSelected={force} onValueChange={setForce} size="sm">
            提前關帳(強制):本期還沒到期也照關
          </Checkbox>
        </ModalBody>
        <ModalFooter>
          <Button variant="flat" onPress={onClose}>
            取消
          </Button>
          <Button color="danger" isLoading={close.isPending} onPress={() => close.mutate()}>
            關帳
          </Button>
        </ModalFooter>
      </ModalContent>
    </Modal>
  )
}

function ChangePlanModal({ sub, onClose, onDone }: { sub: Subscription; onClose: () => void; onDone: () => void }) {
  const [planId, setPlanId] = useState(String(sub.plan_id))
  const { data: plans } = useQuery({ queryKey: ['plans'], queryFn: async () => (await api.get<Plan[]>('/plans')).data })

  /*
   * 封存方案不可轉入(後端 422)。列出來再被擋等於讓人白填一次表單,所以只列 active;
   * 目前方案若已封存仍要看得到(否則下拉顯示空白),但設成不可選。
   */
  const current = (plans ?? []).find((p) => p.id === sub.plan_id)
  const archivedCurrent = current && current.status !== 'active' ? current : null
  const options = [...(archivedCurrent ? [archivedCurrent] : []), ...(plans ?? []).filter((p) => p.status === 'active')]

  const change = useMutation({
    mutationFn: () => api.put(`/subscriptions/${sub.id}`, { plan_id: Number(planId) }),
    onSuccess: () => {
      onDone()
      onClose()
    },
  })
  return (
    <Modal isOpen onClose={onClose} placement="center">
      <ModalContent>
        <ModalHeader className="font-display">換方案 · 訂閱 #{sub.id}</ModalHeader>
        <ModalBody>
          <Select
            label="新方案"
            variant="bordered"
            selectedKeys={[planId]}
            disabledKeys={archivedCurrent ? [String(archivedCurrent.id)] : []}
            onChange={(e) => setPlanId(e.target.value)}
          >
            {options.map((p) => (
              <SelectItem key={String(p.id)}>
                {`${p.name} (${p.code})${p.status === 'active' ? '' : ' · 已封存(目前方案)'}`}
              </SelectItem>
            ))}
          </Select>
        </ModalBody>
        <ModalFooter>
          <Button variant="flat" onPress={onClose}>
            取消
          </Button>
          <Button color="primary" isLoading={change.isPending} onPress={() => change.mutate()}>
            套用
          </Button>
        </ModalFooter>
      </ModalContent>
    </Modal>
  )
}
