import { useRef } from 'react'
import { Link } from 'react-router-dom'
import { Button, Chip } from '@heroui/react'
import { useGSAP } from '@gsap/react'
import gsap from 'gsap'
import { useAuth } from '@/auth'
import { Card, Empty, ErrorState, Loading } from '@/components/bits'
import { useBranding } from '@/lib/branding'
import { apiError } from '@/lib/api'
import { fetchPublicPlans, fmtMoney, fmtNumber, useApi } from '@/lib/self'

/** 公開定價頁(未登入訪客可瀏覽已上架服務方案,點選直接進入註冊 + 結帳一條龍)。 */
export default function PublicPricing() {
  const { member } = useAuth()
  const { namePrimary, nameSecondary, logoUrl } = useBranding()
  const { data, loading, error } = useApi(fetchPublicPlans)
  const root = useRef<HTMLDivElement>(null)

  useGSAP(
    () => {
      if (data) {
        gsap.from('.card', { y: 18, autoAlpha: 0, duration: 0.4, ease: 'power3.out', stagger: 0.06 })
      }
    },
    { scope: root, dependencies: [data] },
  )

  return (
    <div id="public-pricing-page" ref={root} className="min-h-screen bg-bg">
      <header id="public-pricing-header" className="border-b border-border bg-surface/90 backdrop-blur">
        <div className="mx-auto flex max-w-5xl items-center justify-between px-6 py-4">
          <div className="flex items-center gap-2">
            {logoUrl && <img src={logoUrl} alt="" className="h-6 w-6 rounded object-contain" />}
            <span className="font-display text-lg font-bold text-content">
              {namePrimary}
              {nameSecondary && <span className="ml-1 font-normal text-content-muted">{nameSecondary}</span>}
            </span>
          </div>
          <div id="public-pricing-nav" className="flex items-center gap-2">
            {member ? (
              <Button id="public-pricing-dashboard-btn" as={Link} to="/plans" size="sm" color="primary">
                進入會員中心
              </Button>
            ) : (
              <>
                <Button id="public-pricing-login-btn" as={Link} to="/login" size="sm" variant="bordered">
                  登入
                </Button>
                <Button id="public-pricing-register-btn" as={Link} to="/register" size="sm" color="primary">
                  免費註冊
                </Button>
              </>
            )}
          </div>
        </div>
      </header>

      <main id="public-pricing-main" className="mx-auto max-w-5xl space-y-8 px-6 py-10">
        <div id="public-pricing-hero" className="text-center">
          <h1 id="public-pricing-title" className="font-display text-3xl font-bold text-content">
            訂閱方案與計費
          </h1>
          <p id="public-pricing-subtitle" className="mt-2 text-sm text-content-muted">
            月費含固定內含額度,超量依方案單價彈性計費;開通即自動配發 API 金鑰。
          </p>
          {data?.mock_payment_enabled && (
            <div className="mt-3">
              <Chip id="public-pricing-sandbox-chip" size="sm" color="warning" variant="flat">
                目前為假金流沙盒體驗環境
              </Chip>
            </div>
          )}
        </div>

        {loading && <Loading />}
        {error ? <ErrorState message={apiError(error, '載入方案失敗')} /> : null}

        {data && data.plans.length === 0 && (
          <Card id="public-pricing-empty-card">
            <Empty>目前尚未上架公開方案。</Empty>
          </Card>
        )}

        {data && data.plans.length > 0 && (
          <div id="public-pricing-grid" className="grid gap-6 md:grid-cols-2 lg:grid-cols-3">
            {data.plans.map((plan) => (
              <Card key={plan.id} id={`public-plan-card-${plan.code}`}>
                <div className="flex h-full flex-col justify-between gap-5">
                  <div>
                    <h2 id={`public-plan-name-${plan.code}`} className="font-display text-xl font-bold text-content">
                      {plan.name}
                    </h2>
                    <p className="font-mono text-xs text-content-faint">{plan.code}</p>

                    <div id={`public-plan-price-${plan.code}`} className="mt-4 flex items-baseline gap-1">
                      <span className="font-display text-3xl font-bold text-content">
                        {fmtMoney(plan.price_monthly, plan.currency)}
                      </span>
                      <span className="text-xs text-content-faint">/ 月</span>
                    </div>

                    {plan.description && (
                      <p id={`public-plan-desc-${plan.code}`} className="mt-3 text-xs leading-relaxed text-content-muted">
                        {plan.description}
                      </p>
                    )}

                    <div className="mt-5 space-y-2 border-t border-border-soft pt-4">
                      {plan.quotas?.length ? (
                        plan.quotas.map((q) => (
                          <div key={q.feature_code ?? 'u'} className="flex items-baseline justify-between gap-2 text-xs">
                            <span className="font-medium text-content">{q.feature_name ?? q.feature_code}</span>
                            <span className="font-mono text-content-muted">
                              {q.included_quota === null ? '無限' : `${fmtNumber(q.included_quota)} ${q.unit ?? ''}`}
                            </span>
                          </div>
                        ))
                      ) : (
                        <p className="text-xs text-content-faint">基本訂閱方案</p>
                      )}
                    </div>
                  </div>

                  <Button
                    id={`public-plan-cta-${plan.code}`}
                    as={Link}
                    to={member ? '/plans' : `/register?plan=${plan.id}`}
                    color="primary"
                  >
                    {member ? '前往會員中心訂閱' : '註冊並立即訂閱'}
                  </Button>
                </div>
              </Card>
            ))}
          </div>
        )}
      </main>
    </div>
  )
}
