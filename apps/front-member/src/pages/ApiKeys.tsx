import { useRef, useState } from 'react'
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
} from '@heroui/react'
import { useGSAP } from '@gsap/react'
import gsap from 'gsap'
import { Card, Empty, ErrorState, Loading, StatusChip } from '@/components/bits'
import {
  type ApiKey,
  LIVE_STATUSES,
  createApiKey,
  fetchApiKeys,
  fetchSubscriptions,
  fmtDate,
  isExpired,
  revokeApiKey,
  useApi,
} from '@/lib/self'
import { apiError } from '@/lib/api'
import { toastApiError, toastOk } from '@/lib/toast'

/*
 * 會員自助管理 API 金鑰。兩個動作都有不可逆的一面,UI 要把後果說在按下去之前:
 *   - 建立:明文只顯示一次,關掉就拿不回來。
 *   - 撤銷:使用這把金鑰的整合會立刻開始收到 401。
 */
export default function ApiKeys() {
  const { data, loading, error, reload } = useApi(fetchApiKeys)
  const root = useRef<HTMLDivElement>(null)
  const [creating, setCreating] = useState(false)
  const [plaintext, setPlaintext] = useState<string | null>(null)
  const [revoking, setRevoking] = useState<ApiKey | null>(null)

  useGSAP(
    () => {
      if (data) gsap.from('.card', { y: 16, autoAlpha: 0, duration: 0.4, ease: 'power3.out' })
    },
    { scope: root, dependencies: [data] },
  )

  if (loading) return <Loading />
  if (error) return <ErrorState message={apiError(error, '載入金鑰失敗')} />
  if (!data) return null

  return (
    <div ref={root} className="space-y-6">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <h1 className="font-display text-2xl font-bold text-content">API 金鑰</h1>
        <Button color="primary" onPress={() => setCreating(true)}>
          建立金鑰
        </Button>
      </div>

      <Card>
        {data.length === 0 ? (
          <Empty>尚無 API 金鑰。按右上角「建立金鑰」為您的訂閱發行第一把。</Empty>
        ) : (
          <ul className="divide-y divide-border-soft">
            {data.map((k) => {
              const expired = isExpired(k)
              return (
                <li key={k.id} className="flex flex-wrap items-center justify-between gap-3 py-4">
                  <div>
                    <div className="flex items-center gap-3">
                      <span className="font-medium text-content">{k.name}</span>
                      {expired && k.status === 'active' ? (
                        <Chip size="sm" variant="flat" color="default">
                          已到期
                        </Chip>
                      ) : (
                        <StatusChip status={k.status} />
                      )}
                    </div>
                    <div className="mt-1 font-mono text-xs text-content-faint">{k.key_prefix}…</div>
                  </div>
                  <div className="flex items-center gap-4">
                    <div className="text-right text-xs text-content-muted">
                      <div>最後使用:{fmtDate(k.last_used_at)}</div>
                      <div className="text-content-faint">
                        建立:{fmtDate(k.created_at)}
                        {k.expires_at && ` · 到期:${fmtDate(k.expires_at)}`}
                      </div>
                    </div>
                    {k.status === 'active' && !expired && (
                      <Button size="sm" variant="flat" color="danger" onPress={() => setRevoking(k)}>
                        撤銷
                      </Button>
                    )}
                  </div>
                </li>
              )
            })}
          </ul>
        )}
        <p className="mt-4 text-xs text-content-faint">
          基於安全,金鑰明文僅在建立時顯示一次,此處不會再顯示。遺失請撤銷後重新建立。
        </p>
      </Card>

      {creating && (
        <CreateKeyModal
          onClose={() => setCreating(false)}
          onCreated={(plain) => {
            setCreating(false)
            setPlaintext(plain)
            reload()
          }}
        />
      )}

      {revoking && (
        <RevokeKeyModal
          apiKey={revoking}
          onClose={() => setRevoking(null)}
          onRevoked={() => {
            setRevoking(null)
            reload()
          }}
        />
      )}

      <Modal isOpen={!!plaintext} onClose={() => setPlaintext(null)} placement="center" isDismissable={false}>
        <ModalContent>
          <ModalHeader className="font-display text-warning">金鑰只顯示這一次</ModalHeader>
          <ModalBody>
            <p className="text-sm text-content-muted">請立即複製保存。關閉這個視窗後,就無法再取得這把金鑰的明文。</p>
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
    </div>
  )
}

function CreateKeyModal({ onClose, onCreated }: { onClose: () => void; onCreated: (plaintext: string) => void }) {
  const { data: subs, loading } = useApi(fetchSubscriptions)
  const live = (subs ?? []).filter((s) => LIVE_STATUSES.includes(s.status))
  const [subId, setSubId] = useState('')
  const [name, setName] = useState('')
  const [pending, setPending] = useState(false)
  const [err, setErr] = useState('')

  const selected = subId || (live.length === 1 ? String(live[0].id) : '')

  const submit = async () => {
    setPending(true)
    setErr('')
    try {
      const res = await createApiKey(Number(selected), name.trim())
      toastOk(`已建立金鑰「${res.api_key.name}」`, '明文只顯示這一次,請立即保存。')
      onCreated(res.plaintext)
    } catch (e) {
      setErr(apiError(e, '建立失敗'))
    } finally {
      setPending(false)
    }
  }

  return (
    <Modal isOpen onClose={onClose} placement="center">
      <ModalContent>
        <ModalHeader className="font-display">建立 API 金鑰</ModalHeader>
        <ModalBody className="gap-3">
          {!loading && live.length === 0 ? (
            <p className="text-sm text-content-muted">目前沒有生效中的訂閱,無法建立金鑰。</p>
          ) : (
            <Select
              label="訂閱"
              variant="bordered"
              isLoading={loading}
              selectedKeys={selected ? [selected] : []}
              onChange={(e) => setSubId(e.target.value)}
            >
              {live.map((s) => (
                <SelectItem key={String(s.id)}>{`${s.plan?.name ?? '訂閱'} #${s.id}`}</SelectItem>
              ))}
            </Select>
          )}
          <Input
            label="名稱"
            description="用來辨識用途,例如「正式環境」「CI」"
            variant="bordered"
            maxLength={100}
            value={name}
            onValueChange={setName}
          />
          {err && (
            <p role="alert" className="text-sm text-danger">
              {err}
            </p>
          )}
        </ModalBody>
        <ModalFooter>
          <Button variant="flat" onPress={onClose}>
            取消
          </Button>
          <Button color="primary" isDisabled={!selected || !name.trim()} isLoading={pending} onPress={() => void submit()}>
            建立
          </Button>
        </ModalFooter>
      </ModalContent>
    </Modal>
  )
}

function RevokeKeyModal({ apiKey, onClose, onRevoked }: { apiKey: ApiKey; onClose: () => void; onRevoked: () => void }) {
  const [pending, setPending] = useState(false)

  const submit = async () => {
    setPending(true)
    try {
      await revokeApiKey(apiKey.id)
      toastOk(`已撤銷金鑰「${apiKey.name}」`, '使用這把金鑰的呼叫會立刻開始收到 401。')
      onRevoked()
    } catch (e) {
      toastApiError('撤銷失敗', e)
      setPending(false)
    }
  }

  return (
    <Modal isOpen onClose={onClose} placement="center">
      <ModalContent>
        <ModalHeader className="font-display">撤銷 API 金鑰</ModalHeader>
        <ModalBody className="text-sm text-content-muted">
          <p>
            金鑰「{apiKey.name}」(<span className="font-mono">{apiKey.key_prefix}…</span>)會<strong>立刻失效</strong>,
            使用它的整合會開始收到 401。<strong>此操作無法復原</strong>。
          </p>
        </ModalBody>
        <ModalFooter>
          <Button variant="flat" onPress={onClose}>
            取消
          </Button>
          <Button color="danger" isLoading={pending} onPress={() => void submit()}>
            撤銷金鑰
          </Button>
        </ModalFooter>
      </ModalContent>
    </Modal>
  )
}
