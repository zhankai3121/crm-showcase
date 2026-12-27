import { useMemo, useState } from 'react'
import { Navigate } from 'react-router-dom'
import { useQuery } from '@tanstack/react-query'
import { Button, Chip, Input, Switch } from '@heroui/react'
import { api } from '@/lib/api'
import { useAuth } from '@/auth'
import { fmtMoney, fmtNum } from '@/lib/format'
import type { ApiKey, Feature, Member, Paginated, Plan, PlanFeatureQuota, Subscription } from '@/lib/types'
import { PageHeader } from '@/components/ui/PageHeader'
import { StatusChip } from '@/components/ui/StatusChip'
import {
  ApiKeyWizardModal,
  FeatureWizardModal,
  PlanWizardModal,
  SubscriptionWizardModal,
} from '@/components/relations/RelationWizards'
import { RelationEditorModal, type EditTarget } from '@/components/relations/RelationEditorModal'

type EntityKind = 'feature' | 'plan' | 'subscription' | 'apikey'

interface Filters {
  feature: number | null
  plan: number | null
  subscription: number | null
  apikey: number | null
}

const EMPTY_FILTERS: Filters = { feature: null, plan: null, subscription: null, apikey: null }

const KIND_LABELS: Record<EntityKind, string> = {
  feature: '功能',
  plan: '方案',
  subscription: '訂閱',
  apikey: 'API Key',
}

function hasOtherFilterFor(filters: Filters, kind: EntityKind): boolean {
  return (
    (kind !== 'feature' && filters.feature !== null) ||
    (kind !== 'plan' && filters.plan !== null) ||
    (kind !== 'subscription' && filters.subscription !== null) ||
    (kind !== 'apikey' && filters.apikey !== null)
  )
}

function intersect(a: Set<number>, b: Set<number>): Set<number> {
  const out = new Set<number>()
  for (const v of a) {
    if (b.has(v)) out.add(v)
  }
  return out
}

/**
 * 依傳入的多欄條件計算各欄位的交集關聯 ID 集合。
 */
function computeAllowed(
  filters: Filters,
  features: Feature[],
  plans: Plan[],
  subscriptions: Subscription[],
  apiKeys: ApiKey[],
) {
  let featureIds = new Set(features.map((x) => x.id))
  let planIds = new Set(plans.map((x) => x.id))
  let subIds = new Set(subscriptions.map((x) => x.id))
  let keyIds = new Set(apiKeys.map((x) => x.id))

  if (filters.feature !== null) {
    const fId = filters.feature
    const fPlans = new Set(plans.filter((p) => p.plan_feature_quotas?.some((q) => q.feature_id === fId)).map((p) => p.id))
    const fSubs = new Set(subscriptions.filter((s) => fPlans.has(s.plan_id)).map((s) => s.id))
    const fKeys = new Set(apiKeys.filter((k) => fSubs.has(k.subscription_id)).map((k) => k.id))
    featureIds = intersect(featureIds, new Set([fId]))
    planIds = intersect(planIds, fPlans)
    subIds = intersect(subIds, fSubs)
    keyIds = intersect(keyIds, fKeys)
  }

  if (filters.plan !== null) {
    const pId = filters.plan
    const plan = plans.find((p) => p.id === pId)
    const pFeatures = new Set((plan?.plan_feature_quotas ?? []).map((q) => q.feature_id))
    const pSubs = new Set(subscriptions.filter((s) => s.plan_id === pId).map((s) => s.id))
    const pKeys = new Set(apiKeys.filter((k) => pSubs.has(k.subscription_id)).map((k) => k.id))
    featureIds = intersect(featureIds, pFeatures)
    planIds = intersect(planIds, new Set([pId]))
    subIds = intersect(subIds, pSubs)
    keyIds = intersect(keyIds, pKeys)
  }

  if (filters.subscription !== null) {
    const sId = filters.subscription
    const sub = subscriptions.find((s) => s.id === sId)
    const sPlans = new Set(sub ? [sub.plan_id] : [])
    const plan = sub ? plans.find((p) => p.id === sub.plan_id) : undefined
    const sFeatures = new Set((plan?.plan_feature_quotas ?? []).map((q) => q.feature_id))
    const sKeys = new Set(apiKeys.filter((k) => k.subscription_id === sId).map((k) => k.id))
    featureIds = intersect(featureIds, sFeatures)
    planIds = intersect(planIds, sPlans)
    subIds = intersect(subIds, new Set([sId]))
    keyIds = intersect(keyIds, sKeys)
  }

  if (filters.apikey !== null) {
    const kId = filters.apikey
    const key = apiKeys.find((k) => k.id === kId)
    const kSubs = new Set(key ? [key.subscription_id] : [])
    const sub = key ? subscriptions.find((s) => s.id === key.subscription_id) : undefined
    const kPlans = new Set(sub ? [sub.plan_id] : [])
    const plan = sub ? plans.find((p) => p.id === sub.plan_id) : undefined
    const kFeatures = new Set((plan?.plan_feature_quotas ?? []).map((q) => q.feature_id))
    featureIds = intersect(featureIds, kFeatures)
    planIds = intersect(planIds, kPlans)
    subIds = intersect(subIds, kSubs)
    keyIds = intersect(keyIds, new Set([kId]))
  }

  return { featureIds, planIds, subIds, keyIds }
}

export default function RelationExplorer() {
  const { can } = useAuth()
  const canViewRelations = can('relations.view')
  const canViewFeatures = canViewRelations && can('features.view')
  const canViewPlans = canViewRelations && can('plans.view')
  const canViewSubs = canViewRelations && can('subscriptions.view')
  const canViewKeys = canViewRelations && can('apikeys.view')
  const canViewMembers = canViewRelations && can('members.view')

  const canManageFeatures = can('features.manage')
  const canManagePlans = can('plans.manage')
  const canManageSubs = can('subscriptions.manage')
  const canManageKeys = can('apikeys.manage')

  const [filters, setFilters] = useState<Filters>(EMPTY_FILTERS)
  const [filterRelatedOnly, setFilterRelatedOnly] = useState(true)
  const [search, setSearch] = useState({ feature: '', plan: '', subscription: '', apikey: '' })
  const [wizard, setWizard] = useState<EntityKind | null>(null)
  const [editTarget, setEditTarget] = useState<EditTarget | null>(null)

  const featuresQuery = useQuery({
    queryKey: ['features'],
    queryFn: async () => (await api.get<Feature[]>('/features')).data,
    enabled: canViewFeatures,
  })
  const plansQuery = useQuery({
    queryKey: ['plans'],
    queryFn: async () => (await api.get<Plan[]>('/plans')).data,
    enabled: canViewPlans,
  })
  const subsQuery = useQuery({
    queryKey: ['subscriptions', 'relation-all'],
    queryFn: async () => (await api.get<Paginated<Subscription>>('/subscriptions', { params: { per_page: 100 } })).data,
    enabled: canViewSubs,
  })
  const keysQuery = useQuery({
    queryKey: ['api-keys'],
    queryFn: async () => (await api.get<ApiKey[]>('/api-keys')).data,
    enabled: canViewKeys,
  })
  const membersQuery = useQuery({
    queryKey: ['members', 'options'],
    queryFn: async () => (await api.get<Paginated<Member>>('/members', { params: { per_page: 100 } })).data,
    enabled: canViewMembers && (canManagePlans || canManageSubs),
  })

  const features = useMemo(() => featuresQuery.data ?? [], [featuresQuery.data])
  const plans = useMemo(() => plansQuery.data ?? [], [plansQuery.data])
  const subscriptions = useMemo(() => subsQuery.data?.data ?? [], [subsQuery.data])
  const apiKeys = useMemo(() => keysQuery.data ?? [], [keysQuery.data])
  const members = useMemo(() => membersQuery.data?.data ?? [], [membersQuery.data])

  const hasAnyFilter =
    filters.feature !== null || filters.plan !== null || filters.subscription !== null || filters.apikey !== null

  // Faceted multi-column filter：
  // 每一欄的可見項目只套用「其他三欄」的條件，保留同欄可一鍵切換的相容選項。
  const faceted = useMemo(() => {
    const forFeature = computeAllowed({ ...filters, feature: null }, features, plans, subscriptions, apiKeys)
    const forPlan = computeAllowed({ ...filters, plan: null }, features, plans, subscriptions, apiKeys)
    const forSub = computeAllowed({ ...filters, subscription: null }, features, plans, subscriptions, apiKeys)
    const forKey = computeAllowed({ ...filters, apikey: null }, features, plans, subscriptions, apiKeys)
    const combined = computeAllowed(filters, features, plans, subscriptions, apiKeys)

    // 若條件收斂到單一方案，帶出該方案的功能配額表顯示在功能卡片上
    const activeQuotaMap = new Map<number, PlanFeatureQuota>()
    if (combined.planIds.size === 1) {
      const singlePlanId = [...combined.planIds][0]
      const p = plans.find((x) => x.id === singlePlanId)
      for (const q of p?.plan_feature_quotas ?? []) {
        activeQuotaMap.set(q.feature_id, q)
      }
    }

    return {
      featureIds: forFeature.featureIds,
      planIds: forPlan.planIds,
      subIds: forSub.subIds,
      keyIds: forKey.keyIds,
      combined,
      activeQuotaMap,
    }
  }, [filters, features, plans, subscriptions, apiKeys])

  // 點選卡片：同項再點一次即取消該欄；點新項時若與其他欄相容則疊加，若衝突則自動清掉衝突欄位。
  const toggleSelect = (kind: EntityKind, id: number) => {
    setFilters((prev) => {
      if (prev[kind] === id) {
        return { ...prev, [kind]: null }
      }
      const next: Filters = { ...prev, [kind]: id }
      const allowedByNew = computeAllowed({ ...EMPTY_FILTERS, [kind]: id }, features, plans, subscriptions, apiKeys)
      if (kind !== 'feature' && next.feature !== null && !allowedByNew.featureIds.has(next.feature)) next.feature = null
      if (kind !== 'plan' && next.plan !== null && !allowedByNew.planIds.has(next.plan)) next.plan = null
      if (kind !== 'subscription' && next.subscription !== null && !allowedByNew.subIds.has(next.subscription)) next.subscription = null
      if (kind !== 'apikey' && next.apikey !== null && !allowedByNew.keyIds.has(next.apikey)) next.apikey = null
      return next
    })
  }

  const activeChips = useMemo(() => {
    const list: { kind: EntityKind; id: number; label: string }[] = []
    if (filters.feature !== null) {
      const f = features.find((x) => x.id === filters.feature)
      list.push({ kind: 'feature', id: filters.feature, label: f ? `${f.name} (${f.code})` : `#${filters.feature}` })
    }
    if (filters.plan !== null) {
      const p = plans.find((x) => x.id === filters.plan)
      list.push({ kind: 'plan', id: filters.plan, label: p ? `${p.name} (${p.code})` : `#${filters.plan}` })
    }
    if (filters.subscription !== null) {
      const s = subscriptions.find((x) => x.id === filters.subscription)
      list.push({
        kind: 'subscription',
        id: filters.subscription,
        label: s ? `#${s.id} · ${s.member?.name ?? `客戶 #${s.member_id}`}` : `#${filters.subscription}`,
      })
    }
    if (filters.apikey !== null) {
      const k = apiKeys.find((x) => x.id === filters.apikey)
      list.push({ kind: 'apikey', id: filters.apikey, label: k ? `${k.name} (${k.key_prefix}…)` : `#${filters.apikey}` })
    }
    return list
  }, [filters, features, plans, subscriptions, apiKeys])

  // 依搜尋詞與「只顯示關聯」過濾四欄（有「其他欄」條件才過濾本欄）
  const visibleFeatures = useMemo(() => {
    const q = search.feature.trim().toLowerCase()
    const applyFacet = filterRelatedOnly && hasOtherFilterFor(filters, 'feature')
    return features.filter((f) => {
      if (applyFacet && !faceted.featureIds.has(f.id)) return false
      if (!q) return true
      return f.code.toLowerCase().includes(q) || f.name.toLowerCase().includes(q)
    })
  }, [features, search.feature, filterRelatedOnly, filters, faceted.featureIds])

  const visiblePlans = useMemo(() => {
    const q = search.plan.trim().toLowerCase()
    const applyFacet = filterRelatedOnly && hasOtherFilterFor(filters, 'plan')
    return plans.filter((p) => {
      if (applyFacet && !faceted.planIds.has(p.id)) return false
      if (!q) return true
      return p.code.toLowerCase().includes(q) || p.name.toLowerCase().includes(q)
    })
  }, [plans, search.plan, filterRelatedOnly, filters, faceted.planIds])

  const visibleSubs = useMemo(() => {
    const q = search.subscription.trim().toLowerCase()
    const applyFacet = filterRelatedOnly && hasOtherFilterFor(filters, 'subscription')
    return subscriptions.filter((s) => {
      if (applyFacet && !faceted.subIds.has(s.id)) return false
      if (!q) return true
      return (
        String(s.id).includes(q) ||
        (s.member?.name ?? '').toLowerCase().includes(q) ||
        (s.plan?.name ?? '').toLowerCase().includes(q) ||
        (s.plan?.code ?? '').toLowerCase().includes(q)
      )
    })
  }, [subscriptions, search.subscription, filterRelatedOnly, filters, faceted.subIds])

  const visibleKeys = useMemo(() => {
    const q = search.apikey.trim().toLowerCase()
    const applyFacet = filterRelatedOnly && hasOtherFilterFor(filters, 'apikey')
    return apiKeys.filter((k) => {
      if (applyFacet && !faceted.keyIds.has(k.id)) return false
      if (!q) return true
      return (
        k.name.toLowerCase().includes(q) ||
        k.key_prefix.toLowerCase().includes(q) ||
        (k.member?.name ?? '').toLowerCase().includes(q) ||
        String(k.subscription_id).includes(q)
      )
    })
  }, [apiKeys, search.apikey, filterRelatedOnly, filters, faceted.keyIds])

  // 供精靈預填目前聚焦的方案或訂閱
  const focusedPlanId =
    filters.plan ?? (faceted.combined.planIds.size === 1 ? [...faceted.combined.planIds][0] : null)
  const focusedSubId =
    filters.subscription ?? (faceted.combined.subIds.size === 1 ? [...faceted.combined.subIds][0] : null)

  if (!canViewRelations) return <Navigate to="/" replace />

  return (
    <div id="relation-explorer-page" className="flex h-full flex-col">
      <PageHeader
        title="關聯總覽"
        subtitle="多條件跨欄交集篩選：點選任一項目後可繼續點選其他欄位逐步收斂，並直接編輯調整"
        actions={
          <div id="relation-explorer-toolbar" className="flex flex-wrap items-center gap-3">
            <Switch
              id="relation-filter-only-switch"
              size="sm"
              isSelected={filterRelatedOnly}
              onValueChange={setFilterRelatedOnly}
            >
              <span className="text-xs text-content-muted">只顯示關聯項目</span>
            </Switch>
            {hasAnyFilter && (
              <Button id="relation-clear-selection-btn" size="sm" variant="flat" onPress={() => setFilters(EMPTY_FILTERS)}>
                清除全部條件
              </Button>
            )}
          </div>
        }
      />

      {/* 多條件聚焦標籤列 */}
      <div
        id="relation-focus-bar"
        className="mb-4 flex flex-wrap items-center justify-between gap-2 rounded-lg border border-border bg-bg-elevated/50 px-4 py-2.5 text-xs"
      >
        {activeChips.length > 0 ? (
          <div id="relation-focus-summary" className="flex flex-wrap items-center gap-2">
            <span className="text-content-muted">已疊加條件：</span>
            {activeChips.map((c) => (
              <Chip
                key={c.kind}
                id={`relation-filter-chip-${c.kind}`}
                size="sm"
                color="primary"
                variant="flat"
                onClose={() => setFilters((prev) => ({ ...prev, [c.kind]: null }))}
              >
                {KIND_LABELS[c.kind]}：{c.label}
              </Chip>
            ))}
            <span className="ml-1 text-content-faint">→</span>
            <span className="text-content-muted">
              符合：功能 <strong className="font-mono text-content">{faceted.combined.featureIds.size}</strong> · 方案{' '}
              <strong className="font-mono text-content">{faceted.combined.planIds.size}</strong> · 訂閱{' '}
              <strong className="font-mono text-content">{faceted.combined.subIds.size}</strong> · API Keys{' '}
              <strong className="font-mono text-content">{faceted.combined.keyIds.size}</strong>
            </span>
          </div>
        ) : (
          <div id="relation-focus-empty" className="text-content-muted">
            尚未選取條件：點選任一欄位卡片開始篩選，可跨欄疊加多個條件（例如先選「功能」再選「方案」進一步收斂訂閱與 API Keys）。
          </div>
        )}
      </div>

      {/* 四欄連動工作台 */}
      <div id="relation-columns-grid" className="grid flex-1 grid-cols-1 gap-4 lg:grid-cols-2 2xl:grid-cols-4">
        {/* 第 1 欄：功能 */}
        {canViewFeatures && (
          <RelationColumn
            id="relation-col-features"
            title="1. 功能 / 服務"
            count={visibleFeatures.length}
            total={features.length}
            hasFilter={filters.feature !== null}
            searchValue={search.feature}
            onSearchChange={(v) => setSearch((s) => ({ ...s, feature: v }))}
            searchPlaceholder="搜尋代碼或名稱…"
            canCreate={canManageFeatures}
            onCreate={() => setWizard('feature')}
            isLoading={featuresQuery.isLoading}
            emptyText={hasAnyFilter ? '無符合條件的功能' : '尚無功能'}
          >
            {visibleFeatures.map((f) => {
              const isSelected = filters.feature === f.id
              const isRelated = !hasOtherFilterFor(filters, 'feature') || faceted.featureIds.has(f.id)
              const quota = faceted.activeQuotaMap.get(f.id)
              return (
                <EntityCard
                  key={f.id}
                  id={`relation-feature-card-${f.id}`}
                  selected={isSelected}
                  dimmed={hasAnyFilter && !isSelected && !isRelated}
                  onSelect={() => toggleSelect('feature', f.id)}
                  onEdit={canManageFeatures ? () => setEditTarget({ kind: 'feature', item: f }) : undefined}
                >
                  <div className="flex items-center justify-between gap-2">
                    <span className="truncate font-mono text-xs font-semibold text-accent">{f.code}</span>
                    <StatusChip status={f.status} />
                  </div>
                  <div className="mt-1 truncate text-sm font-medium text-content">{f.name}</div>
                  <div className="mt-1 flex flex-wrap items-center gap-1.5 font-mono text-[11px] text-content-faint">
                    <span>{f.unit}</span>
                    <span>·</span>
                    <span>{f.mode}</span>
                    {quota && (
                      <Chip id={`relation-feature-quota-${f.id}`} size="sm" variant="flat" color="secondary" className="h-5 text-[10px]">
                        內含 {quota.included_quota === null ? '∞' : fmtNum(quota.included_quota)}
                        {quota.rate_limit_per_min ? ` · ${quota.rate_limit_per_min}/m` : ''}
                      </Chip>
                    )}
                  </div>
                </EntityCard>
              )
            })}
          </RelationColumn>
        )}

        {/* 第 2 欄：方案 */}
        {canViewPlans && (
          <RelationColumn
            id="relation-col-plans"
            title="2. 方案"
            count={visiblePlans.length}
            total={plans.length}
            hasFilter={filters.plan !== null}
            searchValue={search.plan}
            onSearchChange={(v) => setSearch((s) => ({ ...s, plan: v }))}
            searchPlaceholder="搜尋方案…"
            canCreate={canManagePlans}
            onCreate={() => setWizard('plan')}
            isLoading={plansQuery.isLoading}
            emptyText={hasAnyFilter ? '無符合條件的方案' : '尚無方案'}
          >
            {visiblePlans.map((p) => {
              const isSelected = filters.plan === p.id
              const isRelated = !hasOtherFilterFor(filters, 'plan') || faceted.planIds.has(p.id)
              return (
                <EntityCard
                  key={p.id}
                  id={`relation-plan-card-${p.id}`}
                  selected={isSelected}
                  dimmed={hasAnyFilter && !isSelected && !isRelated}
                  onSelect={() => toggleSelect('plan', p.id)}
                  onEdit={canManagePlans ? () => setEditTarget({ kind: 'plan', item: p }) : undefined}
                >
                  <div className="flex items-center justify-between gap-2">
                    <span className="truncate font-mono text-xs font-semibold text-accent">{p.code}</span>
                    <StatusChip status={p.status} />
                  </div>
                  <div className="mt-1 truncate text-sm font-medium text-content">{p.name}</div>
                  <div className="mt-1 flex items-center justify-between font-mono text-xs text-content-muted">
                    <span>{fmtMoney(p.price_monthly, p.currency)}/月</span>
                    <span className="text-[11px] text-content-faint">
                      {p.plan_feature_quotas?.length ?? 0} 功能 · {p.subscriptions_count ?? 0} 訂閱
                    </span>
                  </div>
                </EntityCard>
              )
            })}
          </RelationColumn>
        )}

        {/* 第 3 欄：訂閱 */}
        {canViewSubs && (
          <RelationColumn
            id="relation-col-subscriptions"
            title="3. 訂閱"
            count={visibleSubs.length}
            total={subscriptions.length}
            hasFilter={filters.subscription !== null}
            searchValue={search.subscription}
            onSearchChange={(v) => setSearch((s) => ({ ...s, subscription: v }))}
            searchPlaceholder="搜尋客戶或方案…"
            canCreate={canManageSubs}
            onCreate={() => setWizard('subscription')}
            isLoading={subsQuery.isLoading}
            emptyText={hasAnyFilter ? '無符合條件的訂閱' : '尚無訂閱'}
          >
            {visibleSubs.map((s) => {
              const isSelected = filters.subscription === s.id
              const isRelated = !hasOtherFilterFor(filters, 'subscription') || faceted.subIds.has(s.id)
              return (
                <EntityCard
                  key={s.id}
                  id={`relation-sub-card-${s.id}`}
                  selected={isSelected}
                  dimmed={hasAnyFilter && !isSelected && !isRelated}
                  onSelect={() => toggleSelect('subscription', s.id)}
                  onEdit={canManageSubs ? () => setEditTarget({ kind: 'subscription', item: s }) : undefined}
                >
                  <div className="flex items-center justify-between gap-2">
                    <span className="font-mono text-xs text-content-faint">#{s.id}</span>
                    <StatusChip status={s.status} />
                  </div>
                  <div className="mt-1 truncate text-sm font-medium text-content">
                    {s.member?.name ?? `客戶 #${s.member_id}`}
                  </div>
                  <div className="mt-1 flex items-center justify-between text-xs text-content-muted">
                    <span className="truncate font-mono text-accent">{s.plan?.name ?? `方案 #${s.plan_id}`}</span>
                    <span className="font-mono text-[11px] text-content-faint">{s.gateway}</span>
                  </div>
                </EntityCard>
              )
            })}
          </RelationColumn>
        )}

        {/* 第 4 欄：API Keys */}
        {canViewKeys && (
          <RelationColumn
            id="relation-col-apikeys"
            title="4. API Keys"
            count={visibleKeys.length}
            total={apiKeys.length}
            hasFilter={filters.apikey !== null}
            searchValue={search.apikey}
            onSearchChange={(v) => setSearch((s) => ({ ...s, apikey: v }))}
            searchPlaceholder="搜尋名稱、前綴或客戶…"
            canCreate={canManageKeys}
            onCreate={() => setWizard('apikey')}
            isLoading={keysQuery.isLoading}
            emptyText={hasAnyFilter ? '無符合條件的 API Key' : '尚無 API Key'}
          >
            {visibleKeys.map((k) => {
              const isSelected = filters.apikey === k.id
              const isRelated = !hasOtherFilterFor(filters, 'apikey') || faceted.keyIds.has(k.id)
              return (
                <EntityCard
                  key={k.id}
                  id={`relation-key-card-${k.id}`}
                  selected={isSelected}
                  dimmed={hasAnyFilter && !isSelected && !isRelated}
                  onSelect={() => toggleSelect('apikey', k.id)}
                  onEdit={canManageKeys ? () => setEditTarget({ kind: 'apikey', item: k }) : undefined}
                >
                  <div className="flex items-center justify-between gap-2">
                    <span className="truncate font-mono text-xs text-accent">{k.key_prefix}…</span>
                    <StatusChip status={k.status} />
                  </div>
                  <div className="mt-1 truncate text-sm font-medium text-content">{k.name}</div>
                  <div className="mt-1 flex items-center justify-between text-xs text-content-faint">
                    <span className="truncate">{k.member?.name ?? `客戶 #${k.member_id}`}</span>
                    <span className="font-mono text-[11px]">訂閱 #{k.subscription_id}</span>
                  </div>
                </EntityCard>
              )
            })}
          </RelationColumn>
        )}
      </div>

      {/* 引導式新增精靈 */}
      <FeatureWizardModal
        isOpen={wizard === 'feature'}
        onClose={() => setWizard(null)}
        plans={plans}
        canManagePlans={canManagePlans}
        onCreated={(id) => setFilters({ ...EMPTY_FILTERS, feature: id })}
      />
      <PlanWizardModal
        isOpen={wizard === 'plan'}
        onClose={() => setWizard(null)}
        features={features}
        members={members}
        canCreateSub={canManageSubs}
        onCreated={(id) => setFilters({ ...EMPTY_FILTERS, plan: id })}
      />
      <SubscriptionWizardModal
        key={`sub-wiz-${focusedPlanId ?? 'none'}-${wizard === 'subscription' ? 'open' : 'closed'}`}
        isOpen={wizard === 'subscription'}
        onClose={() => setWizard(null)}
        defaultPlanId={focusedPlanId}
        plans={plans}
        members={members}
        canIssueKey={canManageKeys}
        onCreated={(id) => setFilters({ ...EMPTY_FILTERS, subscription: id })}
      />
      <ApiKeyWizardModal
        key={`key-wiz-${focusedSubId ?? 'none'}-${wizard === 'apikey' ? 'open' : 'closed'}`}
        isOpen={wizard === 'apikey'}
        onClose={() => setWizard(null)}
        defaultSubId={focusedSubId}
        subscriptions={subscriptions}
        plans={plans}
        onCreated={() => {}}
      />

      {/* 編輯調整 Modal */}
      <RelationEditorModal target={editTarget} plans={plans} features={features} onClose={() => setEditTarget(null)} />
    </div>
  )
}

/* ----------------------------- 欄位容器元件 ----------------------------- */

function RelationColumn({
  id,
  title,
  count,
  total,
  hasFilter,
  searchValue,
  onSearchChange,
  searchPlaceholder,
  canCreate,
  onCreate,
  isLoading,
  emptyText,
  children,
}: {
  id: string
  title: string
  count: number
  total: number
  hasFilter: boolean
  searchValue: string
  onSearchChange: (v: string) => void
  searchPlaceholder: string
  canCreate: boolean
  onCreate: () => void
  isLoading: boolean
  emptyText: string
  children: React.ReactNode
}) {
  return (
    <section
      id={id}
      className={
        'flex min-h-[420px] max-h-[72vh] flex-col rounded-lg border bg-bg-elevated/40 ' +
        (hasFilter ? 'border-accent/60' : 'border-border')
      }
    >
      <div id={`${id}-header`} className="flex items-center justify-between gap-2 border-b border-border px-3 py-2.5">
        <div className="flex items-center gap-2">
          <h2 id={`${id}-title`} className="font-display text-sm font-semibold text-content">
            {title}
          </h2>
          <Chip id={`${id}-count`} size="sm" variant="flat" color={hasFilter ? 'primary' : 'default'} className="h-5 font-mono text-[11px]">
            {count}/{total}
          </Chip>
        </div>
        {canCreate && (
          <Button id={`${id}-add-btn`} size="sm" color="primary" variant="flat" className="h-7 min-w-0 px-2.5 text-xs" onPress={onCreate}>
            + 新增
          </Button>
        )}
      </div>

      <div id={`${id}-search-wrap`} className="border-b border-border-soft px-3 py-2">
        <Input
          id={`${id}-search`}
          size="sm"
          variant="bordered"
          placeholder={searchPlaceholder}
          value={searchValue}
          onValueChange={onSearchChange}
          isClearable
          onClear={() => onSearchChange('')}
        />
      </div>

      <div id={`${id}-list`} className="flex-1 space-y-2 overflow-y-auto p-3">
        {isLoading ? (
          <div className="py-8 text-center font-mono text-xs text-content-faint">載入中…</div>
        ) : count === 0 ? (
          <div className="py-8 text-center text-xs text-content-faint">{emptyText}</div>
        ) : (
          children
        )}
      </div>
    </section>
  )
}

/* ----------------------------- 單筆實體卡片 ----------------------------- */

function EntityCard({
  id,
  selected,
  dimmed,
  onSelect,
  onEdit,
  children,
}: {
  id: string
  selected: boolean
  dimmed: boolean
  onSelect: () => void
  onEdit?: () => void
  children: React.ReactNode
}) {
  return (
    <div
      id={id}
      role="button"
      tabIndex={0}
      onClick={onSelect}
      onKeyDown={(e) => {
        if (e.key === 'Enter' || e.key === ' ') {
          e.preventDefault()
          onSelect()
        }
      }}
      className={
        'cursor-pointer rounded-md border p-2.5 transition-all ' +
        (selected
          ? 'border-accent bg-accent/15 ring-1 ring-accent'
          : dimmed
            ? 'border-border-soft bg-surface/30 opacity-40 hover:opacity-75'
            : 'border-border-soft bg-surface hover:border-accent/50')
      }
    >
      {children}
      {onEdit && (
        <div className="mt-2 flex justify-end border-t border-border-soft/60 pt-1.5">
          <button
            id={`${id}-edit-btn`}
            type="button"
            onClick={(e) => {
              e.stopPropagation()
              onEdit()
            }}
            className="rounded px-2 py-0.5 text-[11px] font-medium text-accent hover:bg-accent/15"
          >
            編輯 / 調整
          </button>
        </div>
      )}
    </div>
  )
}
