import { useRef, useState } from 'react'
import { useNavigate } from 'react-router-dom'
import { Button, Chip, Modal, ModalBody, ModalContent, ModalFooter, ModalHeader } from '@heroui/react'
import { useGSAP } from '@gsap/react'
import gsap from 'gsap'
import { Card, Empty, ErrorState, Loading, StatusChip } from '@/components/bits'
import { apiError } from '@/lib/api'
import { toastApiError, toastOk } from '@/lib/toast'
import {
  cancelScheduledDowngrade,
  cancelSubscription,
  createSubscribeCheckout,
  fetchOverview,
  fetchPlanChangePreview,
  fetchPlans,
  fmtDate,
  fmtMoney,
  fmtNumber,
  reactivateSubscription,
  scheduleDowngrade,
  startCardUpdate,
  useApi,
  type Plan,
  type PlanChangePreview,
} from '@/lib/self'

export default function Plans() {
  const navigate = useNavigate()
  const root = useRef<HTMLDivElement>(null)
  const plansQuery = useApi(fetchPlans)
  const overviewQuery = useApi(fetchOverview)
  const [busyPlanId, setBusyPlanId] = useState<number | null>(null)
  const [busyAction, setBusyAction] = useState<string | null>(null)
  const [upgradePreview, setUpgradePreview] = useState<{ plan: Plan; preview: PlanChangePreview } | null>(null)

  useGSAP(
    () => {
      if (plansQuery.data) {
        gsap.from('.card', { y: 16, autoAlpha: 0, duration: 0.4, ease: 'power3.out', stagger: 0.06 })
      }
    },
    { scope: root, dependencies: [plansQuery.data] },
  )

  if (plansQuery.loading || overviewQuery.loading) return <Loading />
  if (plansQuery.error) return <ErrorState message={apiError(plansQuery.error, '載入方案失敗')} />
  if (!plansQuery.data) return null

  const { plans, mock_payment_enabled: mockEnabled } = plansQuery.data
  const activeSub = overviewQuery.data?.active_subscription ?? null

  const handlePlanClick = async (plan: Plan) => {
    setBusyPlanId(plan.id)
    try {
      if (!activeSub || !activeSub.plan) {
        const created = await createSubscribeCheckout(plan.id)
        navigate(`/mock-checkout/${encodeURIComponent(created.transaction.merchant_trade_no)}`)
        return
      }

      const preview = await fetchPlanChangePreview(plan.id)
      if (preview.mode === 'upgrade') {
        setUpgradePreview({ plan, preview })
        return
      }
      if (preview.mode === 'downgrade') {
        await scheduleDowngrade(activeSub.id, plan.id)
        toastOk('已預約下期降級', `方案將於 ${fmtDate(preview.effective_at)} 切換為「${plan.name}」,本期配額不受影響。`)
        overviewQuery.reload()
        return
      }

      const created = await createSubscribeCheckout(plan.id)
      navigate(`/mock-checkout/${encodeURIComponent(created.transaction.merchant_trade_no)}`)
    } catch (err) {
      toastApiError('操作失敗', err)
    } finally {
      setBusyPlanId(null)
    }
  }

  const confirmUpgrade = async () => {
    if (!upgradePreview) return
    setBusyAction('upgrade')
    try {
      const created = await createSubscribeCheckout(upgradePreview.plan.id)
      setUpgradePreview(null)
      navigate(`/mock-checkout/${encodeURIComponent(created.transaction.merchant_trade_no)}`)
    } catch (err) {
      toastApiError('建立升級結帳單失敗', err)
    } finally {
      setBusyAction(null)
    }
  }

  const handleCancelAtPeriodEnd = async () => {
    if (!activeSub) return
    setBusyAction('cancel')
    try {
      await cancelSubscription(activeSub.id, false)
      toastOk('已預約期末取消', `服務將保留至 ${fmtDate(activeSub.current_period_end)},到期後不再續扣。`)
      overviewQuery.reload()
    } catch (err) {
      toastApiError('取消訂閱失敗', err)
    } finally {
      setBusyAction(null)
    }
  }

  const handleReactivate = async () => {
    if (!activeSub) return
    setBusyAction('reactivate')
    try {
      await reactivateSubscription(activeSub.id)
      toastOk('已恢復自動續訂', '您的訂閱將於期末照常續訂。')
      overviewQuery.reload()
    } catch (err) {
      toastApiError('恢復續訂失敗', err)
    } finally {
      setBusyAction(null)
    }
  }

  const handleCancelDowngrade = async () => {
    if (!activeSub) return
    setBusyAction('cancel-downgrade')
    try {
      await cancelScheduledDowngrade(activeSub.id)
      toastOk('已取消預約降級', '下期將維持目前方案續訂。')
      overviewQuery.reload()
    } catch (err) {
      toastApiError('取消預約失敗', err)
    } finally {
      setBusyAction(null)
    }
  }

  const handleCardUpdate = async () => {
    if (!activeSub) return
    setBusyAction('card-update')
    try {
      const created = await startCardUpdate(activeSub.id)
      navigate(`/mock-checkout/${encodeURIComponent(created.transaction.merchant_trade_no)}`)
    } catch (err) {
      toastApiError('啟動換卡授權失敗', err)
    } finally {
      setBusyAction(null)
    }
  }

  return (
    <div id="member-plans-page" ref={root} className="space-y-6">
      <div id="member-plans-header" className="flex flex-wrap items-end justify-between gap-4">
        <div>
          <h1 id="member-plans-title" className="font-display text-2xl font-bold text-content">
            訂閱方案
          </h1>
          <p id="member-plans-subtitle" className="mt-1 text-sm text-content-muted">
            升級即時生效(按剩餘天數補差額);降級與取消皆於本期結束後生效,已付權益不浪費。
          </p>
        </div>
        {mockEnabled && (
          <Chip id="member-plans-sandbox-chip" size="sm" color="warning" variant="flat">
            假金流沙盒模式啟用中
          </Chip>
        )}
      </div>

      {activeSub && (
        <Card id="member-current-subscription-card" title="目前使用中方案與付款方式">
          <div className="space-y-4">
            <div id="member-current-subscription-row" className="flex flex-wrap items-center justify-between gap-4">
              <div>
                <div className="flex flex-wrap items-center gap-2">
                  <span id="member-current-plan-name" className="font-display text-lg font-bold text-content">
                    {activeSub.plan?.name ?? '—'}
                  </span>
                  <StatusChip status={activeSub.status} />
                  {activeSub.cancel_at_period_end && (
                    <Chip id="member-current-cancel-end-chip" size="sm" color="warning" variant="flat">
                      期末不續訂
                    </Chip>
                  )}
                </div>
                <p id="member-current-plan-period" className="mt-1 font-mono text-xs text-content-muted">
                  本期:{fmtDate(activeSub.current_period_start)} ～ {fmtDate(activeSub.current_period_end)}
                </p>
                <p id="member-current-card-info" className="mt-1 font-mono text-xs text-content-faint">
                  付款卡片:
                  {activeSub.card_last4
                    ? ` ${activeSub.card_brand ?? 'Card'} •••• ${activeSub.card_last4}${activeSub.card_exp ? ` (${activeSub.card_exp})` : ''}`
                    : ' 尚未綁定信用卡'}
                </p>
              </div>
              <div className="flex flex-wrap items-center gap-2">
                {activeSub.plan && (
                  <span id="member-current-plan-price" className="mr-2 font-mono text-base font-semibold text-content">
                    {fmtMoney(activeSub.plan.price_monthly, activeSub.plan.currency)} / 月
                  </span>
                )}
                {mockEnabled && (
                  <Button
                    id="member-update-card-btn"
                    size="sm"
                    variant="bordered"
                    isLoading={busyAction === 'card-update'}
                    onPress={() => void handleCardUpdate()}
                  >
                    更換信用卡
                  </Button>
                )}
                {activeSub.cancel_at_period_end ? (
                  <Button
                    id="member-reactivate-subscription-btn"
                    size="sm"
                    color="primary"
                    isLoading={busyAction === 'reactivate'}
                    onPress={() => void handleReactivate()}
                  >
                    恢復自動續訂
                  </Button>
                ) : (
                  <Button
                    id="member-cancel-subscription-btn"
                    size="sm"
                    variant="bordered"
                    color="danger"
                    isLoading={busyAction === 'cancel'}
                    onPress={() => void handleCancelAtPeriodEnd()}
                  >
                    期末取消訂閱
                  </Button>
                )}
              </div>
            </div>

            {activeSub.cancel_at_period_end && (
              <div
                id="member-cancel-scheduled-banner"
                className="rounded-md border border-warning/40 bg-warning/10 px-4 py-2.5 text-xs text-warning"
              >
                您的訂閱已預約於 <strong>{fmtDate(activeSub.current_period_end)}</strong> 終止;在此之前服務與 API 金鑰仍可正常使用,隨時可點擊「恢復自動續訂」。
              </div>
            )}

            {activeSub.scheduled_plan && (
              <div
                id="member-downgrade-scheduled-banner"
                className="flex flex-wrap items-center justify-between gap-2 rounded-md border border-accent/40 bg-accent/10 px-4 py-2.5 text-xs text-content"
              >
                <span>
                  已預約下期({fmtDate(activeSub.current_period_end)})降級為{' '}
                  <strong>{activeSub.scheduled_plan.name}</strong>(
                  {fmtMoney(activeSub.scheduled_plan.price_monthly, activeSub.scheduled_plan.currency)} / 月)。
                </span>
                <Button
                  id="member-cancel-downgrade-btn"
                  size="sm"
                  variant="flat"
                  isLoading={busyAction === 'cancel-downgrade'}
                  onPress={() => void handleCancelDowngrade()}
                >
                  取消預約降級
                </Button>
              </div>
            )}
          </div>
        </Card>
      )}

      {!mockEnabled && (
        <div
          id="member-plans-disabled-notice"
          className="rounded-lg border border-border bg-surface p-4 text-sm text-content-muted"
        >
          線上金流目前尚未開放自助結帳,如需開通或更換方案請聯繫客服人員。
        </div>
      )}

      {plans.length === 0 ? (
        <Card id="member-plans-empty-card">
          <Empty>目前尚未開放任何可訂閱方案。</Empty>
        </Card>
      ) : (
        <div id="member-plans-grid" className="grid gap-6 md:grid-cols-2 lg:grid-cols-3">
          {plans.map((plan) => {
            const isCurrent =
              activeSub !== null &&
              activeSub.plan?.id === plan.id &&
              (activeSub.status === 'active' || activeSub.status === 'trialing')
            const isScheduledTarget = activeSub?.scheduled_plan?.id === plan.id
            const isUpgrade =
              activeSub?.plan != null &&
              activeSub.plan.currency === plan.currency &&
              Number(plan.price_monthly) > Number(activeSub.plan.price_monthly)
            const isDowngrade =
              activeSub?.plan != null &&
              activeSub.plan.currency === plan.currency &&
              Number(plan.price_monthly) <= Number(activeSub.plan.price_monthly) &&
              !isCurrent

            const buttonLabel = isCurrent
              ? '使用中'
              : isScheduledTarget
                ? '已預約下期降級'
                : isUpgrade
                  ? '升級(補剩餘差額)'
                  : isDowngrade
                    ? '預約下期降級'
                    : '立即訂閱'

            return (
              <Card
                key={plan.id}
                id={`member-plan-card-${plan.code}`}
                className={isCurrent ? 'border-accent/60' : ''}
              >
                <div className="flex h-full flex-col justify-between gap-5">
                  <div>
                    <div className="flex items-start justify-between gap-2">
                      <div>
                        <h2 id={`member-plan-name-${plan.code}`} className="font-display text-xl font-bold text-content">
                          {plan.name}
                        </h2>
                        <p id={`member-plan-code-${plan.code}`} className="font-mono text-xs text-content-faint">
                          {plan.code}
                        </p>
                      </div>
                      {isCurrent && (
                        <Chip id={`member-plan-current-badge-${plan.code}`} size="sm" color="success" variant="flat">
                          目前方案
                        </Chip>
                      )}
                      {isScheduledTarget && (
                        <Chip id={`member-plan-scheduled-badge-${plan.code}`} size="sm" color="primary" variant="flat">
                          下期生效
                        </Chip>
                      )}
                    </div>

                    <div id={`member-plan-price-${plan.code}`} className="mt-4 flex items-baseline gap-1">
                      <span className="font-display text-3xl font-bold text-content">
                        {fmtMoney(plan.price_monthly, plan.currency)}
                      </span>
                      <span className="text-xs text-content-faint">/ 月</span>
                    </div>

                    {plan.description && (
                      <p id={`member-plan-desc-${plan.code}`} className="mt-3 text-xs leading-relaxed text-content-muted">
                        {plan.description}
                      </p>
                    )}

                    <div id={`member-plan-quotas-${plan.code}`} className="mt-5 space-y-2 border-t border-border-soft pt-4">
                      {!plan.quotas || plan.quotas.length === 0 ? (
                        <p className="text-xs text-content-faint">尚無設定功能配額</p>
                      ) : (
                        plan.quotas.map((q) => (
                          <div
                            key={q.feature_code ?? 'unknown'}
                            id={`member-plan-quota-${plan.code}-${q.feature_code ?? 'unknown'}`}
                            className="space-y-0.5 text-xs"
                          >
                            <div className="flex items-baseline justify-between gap-2">
                              <span className="font-medium text-content">{q.feature_name ?? q.feature_code}</span>
                              <span className="font-mono text-content-muted">
                                {q.included_quota === null ? '無限' : `${fmtNumber(q.included_quota)} ${q.unit ?? ''}`}
                                {q.overage_allowed && q.overage_unit_price
                                  ? ` · 超量 ${q.overage_unit_price}/${q.overage_block_size}`
                                  : ''}
                              </span>
                            </div>
                            {q.feature_description && (
                              <p className="text-[11px] text-content-faint">{q.feature_description}</p>
                            )}
                          </div>
                        ))
                      )}
                    </div>
                  </div>

                  <Button
                    id={`member-plan-subscribe-btn-${plan.code}`}
                    color={isCurrent || isScheduledTarget ? 'default' : isDowngrade ? 'secondary' : 'primary'}
                    variant={isCurrent || isScheduledTarget ? 'bordered' : 'solid'}
                    isDisabled={(!mockEnabled && !isDowngrade) || isCurrent || isScheduledTarget}
                    isLoading={busyPlanId === plan.id}
                    onPress={() => void handlePlanClick(plan)}
                  >
                    {buttonLabel}
                  </Button>
                </div>
              </Card>
            )
          })}
        </div>
      )}

      {upgradePreview && (
        <Modal
          id="member-upgrade-preview-modal"
          isOpen
          onClose={() => setUpgradePreview(null)}
          placement="center"
        >
          <ModalContent id="member-upgrade-preview-content">
            <ModalHeader id="member-upgrade-preview-header" className="font-display">
              確認升級至 {upgradePreview.plan.name}(按比例補差額)
            </ModalHeader>
            <ModalBody id="member-upgrade-preview-body" className="gap-3 text-sm">
              <p className="text-content-muted">
                本期剩餘約 <strong className="font-mono text-content">{upgradePreview.preview.remaining_days}</strong> /{' '}
                {upgradePreview.preview.total_days} 天,升級後新配額<strong>立即生效</strong>,原週期到期日維持不變。
              </p>
              <dl
                id="member-upgrade-preview-breakdown"
                className="space-y-2 rounded-md border border-border-soft bg-bg p-4 font-mono text-xs"
              >
                <div className="flex justify-between">
                  <dt className="text-content-faint">新方案剩餘期間費用</dt>
                  <dd>{fmtMoney(upgradePreview.preview.new_period_cost ?? '0', upgradePreview.preview.currency)}</dd>
                </div>
                <div className="flex justify-between">
                  <dt className="text-content-faint">原方案未使用折抵</dt>
                  <dd className="text-success">
                    - {fmtMoney(upgradePreview.preview.credit_amount ?? '0', upgradePreview.preview.currency)}
                  </dd>
                </div>
                <div className="flex justify-between border-t border-border pt-2 text-sm font-bold text-content">
                  <dt>本次應補差額</dt>
                  <dd id="member-upgrade-due-amount" className="text-accent">
                    {fmtMoney(upgradePreview.preview.amount, upgradePreview.preview.currency)}
                  </dd>
                </div>
              </dl>
            </ModalBody>
            <ModalFooter id="member-upgrade-preview-footer">
              <Button id="member-upgrade-cancel-btn" variant="flat" onPress={() => setUpgradePreview(null)}>
                取消
              </Button>
              <Button
                id="member-upgrade-confirm-btn"
                color="primary"
                isLoading={busyAction === 'upgrade'}
                onPress={() => void confirmUpgrade()}
              >
                前往收銀台補差額
              </Button>
            </ModalFooter>
          </ModalContent>
        </Modal>
      )}
    </div>
  )
}
