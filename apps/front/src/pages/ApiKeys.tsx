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
  Snippet,
  useDisclosure,
} from '@heroui/react'
import type { ColumnDef } from '@tanstack/react-table'
import { api, apiError } from '@/lib/api'
import { toastApiError, toastOk } from '@/lib/toast'
import { useConfirm } from '@/components/ui/ConfirmDialog'
import type { ApiKey, Paginated, Subscription } from '@/lib/types'
import { PageHeader } from '@/components/ui/PageHeader'
import { QueryState } from '@/components/ui/QueryState'
import { DataTable } from '@/components/ui/DataTable'
import { StatusChip } from '@/components/ui/StatusChip'
import { fmtDateTime } from '@/lib/format'

const isExpired = (key: ApiKey): boolean => key.expires_at !== null && new Date(key.expires_at).getTime() <= Date.now()

export default function ApiKeys() {
  const qc = useQueryClient()
  const issue = useDisclosure()
  const { confirm, dialog } = useConfirm()
  const [plaintext, setPlaintext] = useState<string | null>(null)
  const [rotating, setRotating] = useState<ApiKey | null>(null)

  const { data, isLoading, error } = useQuery({
    queryKey: ['api-keys'],
    queryFn: async () => (await api.get<ApiKey[]>('/api-keys')).data,
  })

  const revoke = useMutation({
    mutationFn: (key: ApiKey) => api.delete(`/api-keys/${key.id}`),
    onSuccess: (_r, key) => {
      qc.invalidateQueries({ queryKey: ['api-keys'] })
      toastOk(`已撤銷金鑰「${key.name}」`, '使用這把金鑰的呼叫會立刻開始收到 401。')
    },
    onError: (e) => toastApiError('撤銷失敗', e),
  })

  // 撤銷不可逆,而且會立刻打斷訂閱戶的服務 → 要求逐字輸入金鑰名稱。
  // 打勾式確認會變成肌肉記憶,輸入式不會。
  const askRevoke = useCallback(async (key: ApiKey) => {
    const ok = await confirm({
      title: '撤銷 API 金鑰',
      body: (
        <>
          金鑰 <span className="font-mono text-accent">{key.key_prefix}…</span>(
          {key.member?.name ?? `客戶 #${key.member_id}`})將立即失效,
          <strong>此操作不可復原</strong>。使用這把金鑰的整合會馬上收到 401。
        </>
      ),
      phrase: key.name,
      confirmLabel: '撤銷金鑰',
    })
    if (ok) revoke.mutate(key)
  }, [confirm, revoke])

  const columns = useMemo<ColumnDef<ApiKey>[]>(
    () => [
      { header: '名稱', accessorKey: 'name' },
      { header: '前綴', accessorKey: 'key_prefix', cell: ({ getValue }) => <span className="font-mono text-accent">{getValue<string>()}…</span> },
      { header: '客戶', id: 'member', cell: ({ row }) => <span className="text-sm">{row.original.member?.name ?? `#${row.original.member_id}`}</span> },
      { header: '訂閱', accessorKey: 'subscription_id', cell: ({ getValue }) => <span className="font-mono text-xs text-content-faint">#{getValue<number>()}</span> },
      {
        header: '狀態',
        accessorKey: 'status',
        cell: ({ row }) =>
          row.original.status === 'active' && isExpired(row.original) ? (
            <Chip size="sm" variant="flat">
              已到期
            </Chip>
          ) : (
            <StatusChip status={row.original.status} />
          ),
      },
      { header: '到期', accessorKey: 'expires_at', cell: ({ getValue }) => <span className="text-xs text-content-muted">{fmtDateTime(getValue<string | null>())}</span> },
      { header: '最後使用', accessorKey: 'last_used_at', cell: ({ getValue }) => <span className="text-xs text-content-muted">{fmtDateTime(getValue<string | null>())}</span> },
      {
        header: '',
        id: 'actions',
        cell: ({ row }) =>
          row.original.status === 'active' && !isExpired(row.original) ? (
            <div className="flex justify-end gap-2">
              <Button size="sm" variant="flat" onPress={() => setRotating(row.original)}>
                輪換
              </Button>
              <Button size="sm" variant="flat" color="danger" onPress={() => askRevoke(row.original)}>
                撤銷
              </Button>
            </div>
          ) : null,
      },
    ],
    [askRevoke],
  )

  return (
    <div>
      <PageHeader
        title="API Keys"
        subtitle="訂閱戶呼叫憑證(只存雜湊)"
        actions={
          <Button color="primary" onPress={issue.onOpen}>
            發行金鑰
          </Button>
        }
      />
      <QueryState isLoading={isLoading} error={error} empty={data?.length === 0}>
        {data && <DataTable columns={columns} data={data} />}
      </QueryState>

      {rotating && (
        <RotateModal
          apiKey={rotating}
          onClose={() => setRotating(null)}
          onRotated={(plain) => {
            setRotating(null)
            setPlaintext(plain)
            qc.invalidateQueries({ queryKey: ['api-keys'] })
          }}
        />
      )}

      <IssueModal
        disc={issue}
        onIssued={(plain) => {
          setPlaintext(plain)
          qc.invalidateQueries({ queryKey: ['api-keys'] })
        }}
      />

      <Modal isOpen={!!plaintext} onClose={() => setPlaintext(null)} placement="center">
        <ModalContent>
          <ModalHeader className="font-display text-warning">⚠️ 金鑰只顯示這一次</ModalHeader>
          <ModalBody>
            <p className="text-sm text-content-muted">請立即複製保存,關閉後無法再次取得明文。</p>
            <Snippet hideSymbol variant="bordered" className="font-mono">
              {plaintext ?? ''}
            </Snippet>
          </ModalBody>
          <ModalFooter>
            <Button color="primary" onPress={() => setPlaintext(null)}>
              我已保存
            </Button>
          </ModalFooter>
        </ModalContent>
      </Modal>

      {dialog}
    </div>
  )
}

function IssueModal({ disc, onIssued }: { disc: ReturnType<typeof useDisclosure>; onIssued: (plain: string) => void }) {
  const [subId, setSubId] = useState('')
  const [name, setName] = useState('')
  const [expiresOn, setExpiresOn] = useState('')
  const [err, setErr] = useState('')
  const { data: subs } = useQuery({
    queryKey: ['subscriptions'],
    queryFn: async () => (await api.get<Paginated<Subscription>>('/subscriptions')).data,
  })

  const issue = useMutation({
    mutationFn: () =>
      api.post<{ plaintext: string }>(`/subscriptions/${subId}/api-keys`, {
        name,
        // 選的是「日期」:當天結束才到期(本地時區),不是當天 00:00 就失效。
        expires_at: expiresOn ? new Date(`${expiresOn}T23:59:59`).toISOString() : undefined,
      }),
    onSuccess: (r) => {
      onIssued(r.data.plaintext)
      setSubId('')
      setName('')
      setExpiresOn('')
      disc.onClose()
    },
    onError: (e) => setErr(apiError(e, '發行失敗')),
  })

  return (
    <Modal isOpen={disc.isOpen} onOpenChange={disc.onOpenChange} placement="center">
      <ModalContent>
        {(close) => (
          <>
            <ModalHeader className="font-display">發行 API Key</ModalHeader>
            <ModalBody className="gap-3">
              <Select label="訂閱" variant="bordered" selectedKeys={subId ? [subId] : []} onChange={(e) => setSubId(e.target.value)}>
                {(subs?.data ?? []).map((s) => (
                  <SelectItem key={String(s.id)}>{`#${s.id} · ${s.member?.name ?? s.member_id} · ${s.plan?.code ?? s.plan_id}`}</SelectItem>
                ))}
              </Select>
              <Input label="名稱 / 標籤" variant="bordered" value={name} onValueChange={setName} />
              <Input
                type="date"
                label="到期日(選填)"
                description="留空 = 不過期。有定期換鑰政策的客戶建議設定。"
                variant="bordered"
                value={expiresOn}
                onValueChange={setExpiresOn}
              />
              {err && <p className="text-sm text-danger">{err}</p>}
            </ModalBody>
            <ModalFooter>
              <Button variant="flat" onPress={close}>
                取消
              </Button>
              <Button color="primary" isDisabled={!subId || !name} isLoading={issue.isPending} onPress={() => issue.mutate()}>
                發行
              </Button>
            </ModalFooter>
          </>
        )}
      </ModalContent>
    </Modal>
  )
}

/*
 * 輪換:發一把新鑰(沿用舊鑰的 IP 白名單),舊鑰在寬限後到期,中間新舊並行,客戶有時間換設定。
 * 金鑰外洩時選「立刻」:舊鑰馬上失效。
 */
const GRACE_OPTIONS = [
  { key: '0', label: '立刻失效(金鑰外洩時)' },
  { key: '1', label: '1 小時' },
  { key: '24', label: '24 小時(建議)' },
  { key: '72', label: '3 天' },
  { key: '168', label: '7 天' },
]

function RotateModal({ apiKey, onClose, onRotated }: { apiKey: ApiKey; onClose: () => void; onRotated: (plain: string) => void }) {
  const [grace, setGrace] = useState('24')
  const rotate = useMutation({
    mutationFn: () => api.post<{ plaintext: string }>(`/api-keys/${apiKey.id}/rotate`, { grace_hours: Number(grace) }),
    onSuccess: (r) => {
      toastOk(`已輪換金鑰「${apiKey.name}」`, grace === '0' ? '舊金鑰已立刻失效。' : `舊金鑰會在 ${GRACE_OPTIONS.find((o) => o.key === grace)?.label} 後失效。`)
      onRotated(r.data.plaintext)
    },
    onError: (e) => toastApiError('輪換失敗', e),
  })

  return (
    <Modal isOpen onClose={onClose} placement="center">
      <ModalContent>
        <ModalHeader className="font-display">輪換 API 金鑰</ModalHeader>
        <ModalBody className="gap-3 text-sm text-content-muted">
          <p>
            會為「{apiKey.member?.name ?? `客戶 #${apiKey.member_id}`}」發行一把新金鑰(IP 白名單沿用),
            舊金鑰 <span className="font-mono text-accent">{apiKey.key_prefix}…</span> 在寬限期結束時失效。
          </p>
          <Select label="舊金鑰寬限" variant="bordered" selectedKeys={[grace]} onChange={(e) => setGrace(e.target.value || '24')}>
            {GRACE_OPTIONS.map((o) => (
              <SelectItem key={o.key}>{o.label}</SelectItem>
            ))}
          </Select>
        </ModalBody>
        <ModalFooter>
          <Button variant="flat" onPress={onClose}>
            取消
          </Button>
          <Button color={grace === '0' ? 'danger' : 'primary'} isLoading={rotate.isPending} onPress={() => rotate.mutate()}>
            輪換
          </Button>
        </ModalFooter>
      </ModalContent>
    </Modal>
  )
}
