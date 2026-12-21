import { useRef, useState } from 'react'
import { useNavigate } from 'react-router-dom'
import { Button, Chip, Input, Select, SelectItem } from '@heroui/react'
import { useGSAP } from '@gsap/react'
import gsap from 'gsap'
import { Card, Empty, ErrorState, Loading, StatusChip } from '@/components/bits'
import {
  createInvoiceCheckout,
  fetchBillingProfile,
  fetchInvoices,
  fetchOverview,
  fmtDate,
  fmtMoney,
  updateBillingProfile,
  useApi,
  type BillingProfile,
} from '@/lib/self'
import { apiError } from '@/lib/api'
import { toastApiError, toastOk } from '@/lib/toast'

const EINVOICE_STATUS_LABEL: Record<string, { label: string; color: 'default' | 'success' | 'warning' | 'danger' }> = {
  issued: { label: '已開立', color: 'success' },
  voided: { label: '已作廢', color: 'danger' },
  credited: { label: '已折讓', color: 'warning' },
}

export default function Invoices() {
  const navigate = useNavigate()
  const [page, setPage] = useState(1)
  const [payingId, setPayingId] = useState<number | null>(null)
  const { data, loading, error } = useApi(() => fetchInvoices(page), [page])
  const overview = useApi(fetchOverview)
  const root = useRef<HTMLDivElement>(null)

  useGSAP(
    () => {
      if (data) gsap.from('.card', { y: 16, autoAlpha: 0, duration: 0.4, ease: 'power3.out' })
    },
    { scope: root, dependencies: [data] },
  )

  if (loading) return <Loading />
  if (error) return <ErrorState message={apiError(error, '載入帳單失敗')} />
  if (!data) return null

  const mockEnabled = overview.data?.mock_payment_enabled ?? false

  const handlePayInvoice = async (invoiceId: number) => {
    setPayingId(invoiceId)
    try {
      const created = await createInvoiceCheckout(invoiceId)
      navigate(`/mock-checkout/${encodeURIComponent(created.transaction.merchant_trade_no)}`)
    } catch (err) {
      toastApiError('建立補繳結帳單失敗', err)
    } finally {
      setPayingId(null)
    }
  }

  return (
    <div id="member-invoices-page" ref={root} className="space-y-6">
      <h1 id="member-invoices-title" className="font-display text-2xl font-bold text-content">
        帳單與電子發票
      </h1>

      <BillingProfileCard />

      <Card id="member-invoices-card" title="歷史帳單">
        {data.data.length === 0 ? (
          <Empty>尚無帳單。</Empty>
        ) : (
          <div className="overflow-x-auto">
            <table id="member-invoices-table" className="w-full text-sm">
              <thead>
                <tr className="border-b border-border text-left text-xs text-content-faint">
                  <th className="pb-3 font-medium">編號</th>
                  <th className="pb-3 font-medium">期間</th>
                  <th className="pb-3 text-right font-medium">月費</th>
                  <th className="pb-3 text-right font-medium">超量</th>
                  <th className="pb-3 text-right font-medium">合計</th>
                  <th className="pb-3 font-medium">電子發票</th>
                  <th className="pb-3 text-right font-medium">狀態</th>
                  {mockEnabled && <th className="pb-3 text-right font-medium">操作</th>}
                </tr>
              </thead>
              <tbody className="divide-y divide-border-soft">
                {data.data.map((inv) => {
                  const refunded = Number(inv.refunded_amount ?? 0)
                  const einvMeta = inv.einvoice_status ? EINVOICE_STATUS_LABEL[inv.einvoice_status] : null
                  return (
                    <tr key={inv.id} id={`member-invoice-row-${inv.id}`} className="text-content">
                      <td className="py-3 font-mono">#{inv.id}</td>
                      <td className="py-3 text-content-muted">
                        {fmtDate(inv.period_start)} ～ {fmtDate(inv.period_end)}
                      </td>
                      <td className="py-3 text-right font-mono">{fmtMoney(inv.flat_amount, inv.currency)}</td>
                      <td className="py-3 text-right font-mono">{fmtMoney(inv.overage_amount, inv.currency)}</td>
                      <td className="py-3 text-right font-mono">
                        <div className="font-semibold">{fmtMoney(inv.total_amount, inv.currency)}</div>
                        {refunded > 0 && (
                          <div id={`member-invoice-refunded-${inv.id}`} className="text-xs text-warning">
                            已退 {fmtMoney(inv.refunded_amount ?? '0', inv.currency)}
                          </div>
                        )}
                      </td>
                      <td id={`member-invoice-einvoice-${inv.id}`} className="py-3 font-mono text-xs text-content-faint">
                        <div className="flex flex-wrap items-center gap-1.5">
                          <span>{inv.einvoice_number ?? '—'}</span>
                          {einvMeta && (
                            <Chip size="sm" variant="flat" color={einvMeta.color}>
                              {einvMeta.label}
                            </Chip>
                          )}
                        </div>
                        {inv.einvoice_allowance_number && (
                          <div id={`member-invoice-allowance-${inv.id}`} className="mt-0.5 text-[11px] text-warning">
                            折讓:{inv.einvoice_allowance_number}
                          </div>
                        )}
                      </td>
                      <td className="py-3 text-right">
                        <StatusChip status={inv.status} />
                      </td>
                      {mockEnabled && (
                        <td className="py-3 text-right">
                          {inv.status === 'issued' ? (
                            <Button
                              id={`member-invoice-pay-btn-${inv.id}`}
                              size="sm"
                              color="primary"
                              isLoading={payingId === inv.id}
                              onPress={() => void handlePayInvoice(inv.id)}
                            >
                              線上付款
                            </Button>
                          ) : (
                            <span className="text-xs text-content-faint">—</span>
                          )}
                        </td>
                      )}
                    </tr>
                  )
                })}
              </tbody>
            </table>
          </div>
        )}

        {data.last_page > 1 && (
          <div className="mt-5 flex items-center justify-between">
            <span className="text-xs text-content-faint">
              第 {data.current_page} / {data.last_page} 頁
            </span>
            <div className="flex gap-2">
              <Button
                id="member-invoices-prev-btn"
                size="sm"
                variant="bordered"
                isDisabled={page <= 1}
                onPress={() => setPage((p) => Math.max(1, p - 1))}
              >
                上一頁
              </Button>
              <Button
                id="member-invoices-next-btn"
                size="sm"
                variant="bordered"
                isDisabled={page >= data.last_page}
                onPress={() => setPage((p) => p + 1)}
              >
                下一頁
              </Button>
            </div>
          </div>
        )}
      </Card>
    </div>
  )
}

const DEFAULT_PROFILE: BillingProfile = {
  company: null,
  invoice_type: 'b2c',
  tax_id: null,
  carrier_type: 'none',
  carrier_code: null,
}

function BillingProfileCard() {
  const profileQuery = useApi(fetchBillingProfile)
  const [draft, setDraft] = useState<BillingProfile | null>(null)
  const [saving, setSaving] = useState(false)
  const form = draft ?? profileQuery.data ?? DEFAULT_PROFILE

  const setForm = (next: BillingProfile) => setDraft(next)

  const save = async () => {
    setSaving(true)
    try {
      const updated = await updateBillingProfile(form)
      setDraft(updated)
      toastOk('發票設定已儲存', '之後開立的電子發票將套用最新設定。')
    } catch (err) {
      toastApiError('儲存發票設定失敗', err)
    } finally {
      setSaving(false)
    }
  }

  return (
    <Card id="member-billing-profile-card" title="電子發票與統編 / 載具設定">
      <div id="member-billing-profile-grid" className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
        <Select
          id="member-billing-invoice-type"
          label="發票類型"
          size="sm"
          variant="bordered"
          selectedKeys={[form.invoice_type]}
          onChange={(e) =>
            e.target.value && setForm({ ...form, invoice_type: e.target.value as BillingProfile['invoice_type'] })
          }
        >
          <SelectItem key="b2c">個人戶 (B2C)</SelectItem>
          <SelectItem key="b2b">公司戶 / 三聯式 (B2B)</SelectItem>
        </Select>

        {form.invoice_type === 'b2b' ? (
          <>
            <Input
              id="member-billing-tax-id"
              label="統一編號 (8 碼)"
              size="sm"
              variant="bordered"
              placeholder="12345678"
              value={form.tax_id ?? ''}
              onValueChange={(v) => setForm({ ...form, tax_id: v })}
            />
            <Input
              id="member-billing-company"
              label="公司抬頭"
              size="sm"
              variant="bordered"
              placeholder="範例科技有限公司"
              value={form.company ?? ''}
              onValueChange={(v) => setForm({ ...form, company: v })}
            />
          </>
        ) : (
          <>
            <Select
              id="member-billing-carrier-type"
              label="載具類型"
              size="sm"
              variant="bordered"
              selectedKeys={[form.carrier_type]}
              onChange={(e) =>
                e.target.value && setForm({ ...form, carrier_type: e.target.value as BillingProfile['carrier_type'] })
              }
            >
              <SelectItem key="none">會員載具(預設)</SelectItem>
              <SelectItem key="mobile">手機條碼</SelectItem>
              <SelectItem key="natural_person">自然人憑證</SelectItem>
              <SelectItem key="donate">愛心捐贈碼</SelectItem>
            </Select>
            {form.carrier_type !== 'none' && (
              <Input
                id="member-billing-carrier-code"
                label={form.carrier_type === 'donate' ? '捐贈碼' : '載具條碼'}
                size="sm"
                variant="bordered"
                placeholder={form.carrier_type === 'mobile' ? '/AB12345' : form.carrier_type === 'donate' ? '919' : 'AB12345678901234'}
                value={form.carrier_code ?? ''}
                onValueChange={(v) => setForm({ ...form, carrier_code: v })}
              />
            )}
          </>
        )}

        <div className="flex items-end">
          <Button
            id="member-billing-profile-save-btn"
            size="sm"
            color="primary"
            isLoading={saving}
            onPress={() => void save()}
          >
            儲存發票設定
          </Button>
        </div>
      </div>
    </Card>
  )
}
