<?php

namespace App\Services;

use App\Models\Invoice;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\UsageRecord;
use App\Support\OverageCalculator;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * 計費 / 關帳引擎(CONTRACTS §6)。全在 dbap 跑(唯一 DB 寫入權威),api 不碰。
 * 冪等:invoice 唯一鍵 (subscription_id, period_start) 擋同期重開;auto + manual 撞期也安全。
 */
class BillingService
{
    public function __construct(private readonly EntitlementService $entitlements) {}

    /**
     * 關單筆訂閱本期帳(§6.2)。
     * 回傳 closed=false 代表沒開新帳(already_closed / period_not_ended)。
     * 試用中(trialing)的訂閱到期時不開帳,而是轉為正式訂閱:closed=true、converted=true、invoice=null(§6.5)。
     *
     * @return array{closed: bool, reason?: string, invoice: ?Invoice, subscription?: Subscription, converted?: bool, canceled_at_end?: bool, switched_plan?: array{from: int, to: int}|null}
     */
    public function closePeriod(Subscription $subscription, ?int $actorId = null, bool $force = false): array
    {
        $result = DB::transaction(function () use ($subscription, $force) {
            $sub = Subscription::with('plan.planFeatureQuotas.feature')
                ->lockForUpdate()
                ->findOrFail($subscription->id);

            // 既有同期 invoice → 已關過,冪等 no-op(防 auto + manual 撞期)。
            // 例外:預付型金流訂閱(gateway !== 'manual')的首期 / 當期帳單在週期「開始」時即已 paid,
            // 到期(或 force)時應推進到下一期並開立下一期帳單(含前期未結算超量)。
            $existing = Invoice::where('subscription_id', $sub->id)
                ->where('period_start', $sub->current_period_start)
                ->first();
            $isPrepaidSettled = $existing !== null
                && $existing->status === 'paid'
                && $existing->gateway_invoice_ref !== null
                && $sub->gateway !== 'manual';

            if ($existing !== null && ! $isPrepaidSettled) {
                return ['closed' => false, 'reason' => 'already_closed', 'invoice' => $existing];
            }

            // 未到期且非強制 → 不關(防手動重複點擊把下一期也關掉、重覆收月費)。
            if (! $force && $sub->current_period_end->isFuture()) {
                return ['closed' => false, 'reason' => 'period_not_ended', 'invoice' => null];
            }

            // 試用到期 → 轉正式訂閱,不開帳(試用期用量不計費)。
            // 記下試用結束的邊界:下一次關帳以它為用量下界,否則轉正後第一張帳單
            // 找不到「上一張帳單」當邊界,會把整段試用期的用量一起算進去。
            if ($sub->status === 'trialing') {
                // 走到這裡而期末還在未來 = 管理員強制提前轉正 → 邊界是現在。
                $boundary = $sub->current_period_end->isFuture() ? Carbon::now() : $sub->current_period_end->copy();
                $sub->update([
                    'status' => 'active',
                    'trial_ended_at' => $boundary,
                    'current_period_start' => $boundary,
                    'current_period_end' => $boundary->copy()->addMonth(),
                ]);

                return ['closed' => true, 'converted' => true, 'invoice' => null, 'subscription' => $sub];
            }

            $plan = $sub->plan;
            if ($plan === null) {
                // 外鍵保證訂閱掛在方案上;沒有方案就沒有月費可算,不能猜。
                throw new RuntimeException("subscription {$sub->id} 沒有方案,無法關帳。");
            }

            // 金額全程走 BigDecimal(鐵則6):float 相加在多筆功能累積後會偏離,
            // 而 DB 有 total = flat + overage 的 CHECK,靠轉型四捨五入「剛好」對上不是保證。
            $overage = $this->overageAmount($sub, $plan);
            $oldEnd = $sub->current_period_end->copy();

            // 期末取消(cancel_at_period_end):本期結束即終止,不再續訂下期。
            // 預付型訂閱本期月費已付,若有未結算超量則補開一張超量結算單(月費 0);人工後付型照常結算本期。
            if ($sub->cancel_at_period_end) {
                $finalInvoice = null;
                if (! $isPrepaidSettled) {
                    $flat = BigDecimal::of($plan->price_monthly);
                    $finalInvoice = Invoice::create([
                        'subscription_id' => $sub->id,
                        'period_start' => $sub->current_period_start,
                        'period_end' => $sub->current_period_end,
                        'flat_amount' => (string) $flat,
                        'overage_amount' => (string) $overage,
                        'total_amount' => (string) $flat->plus($overage),
                        'currency' => $plan->currency,
                        'status' => 'draft',
                    ]);
                } elseif ($overage->isPositive()) {
                    $finalInvoice = Invoice::create([
                        'subscription_id' => $sub->id,
                        'period_start' => $oldEnd,
                        'period_end' => $oldEnd->copy()->addSecond(),
                        'flat_amount' => '0.00',
                        'overage_amount' => (string) $overage,
                        'total_amount' => (string) $overage,
                        'currency' => $plan->currency,
                        'status' => 'draft',
                    ]);
                }

                $sub->update([
                    'status' => 'canceled',
                    'canceled_at' => Carbon::now(),
                    'cancel_at_period_end' => false,
                    'scheduled_plan_id' => null,
                ]);

                return [
                    'closed' => true,
                    'canceled_at_end' => true,
                    'invoice' => $finalInvoice,
                    'subscription' => $sub,
                ];
            }

            // 排程降級(scheduled_plan_id):推進新週期時切換至預約方案並以新方案月費計價。
            $switchedPlan = null;
            $nextPlan = $plan;
            if ($sub->scheduled_plan_id !== null) {
                $candidate = Plan::find($sub->scheduled_plan_id);
                if ($candidate !== null && $candidate->status === 'active') {
                    $nextPlan = $candidate;
                    $switchedPlan = ['from' => $plan->id, 'to' => $candidate->id];
                }
            }

            $billingPlan = $isPrepaidSettled ? $nextPlan : $plan;
            $flat = BigDecimal::of($billingPlan->price_monthly);

            $invoiceStart = $isPrepaidSettled ? $oldEnd : $sub->current_period_start;
            $invoiceEnd = $isPrepaidSettled ? $oldEnd->copy()->addMonth() : $sub->current_period_end;

            if ($isPrepaidSettled) {
                $nextExisting = Invoice::where('subscription_id', $sub->id)
                    ->where('period_start', $invoiceStart)
                    ->first();
                if ($nextExisting !== null) {
                    return ['closed' => false, 'reason' => 'already_closed', 'invoice' => $nextExisting];
                }
            }

            $invoice = Invoice::create([
                'subscription_id' => $sub->id,
                'period_start' => $invoiceStart,
                'period_end' => $invoiceEnd,
                'flat_amount' => (string) $flat,
                'overage_amount' => (string) $overage,
                'total_amount' => (string) $flat->plus($overage),
                'currency' => $billingPlan->currency,
                'status' => 'draft',                    // MVP:管理員手動 issue / 標付
            ]);

            // 推進週期:新 start = 舊 end;新 end = 舊 end + 1 月;若有排程降級一併生效。
            $subAttrs = [
                'current_period_start' => $oldEnd,
                'current_period_end' => $oldEnd->copy()->addMonth(),
            ];
            if ($switchedPlan !== null) {
                $subAttrs['plan_id'] = $switchedPlan['to'];
                $subAttrs['scheduled_plan_id'] = null;
            } elseif ($sub->scheduled_plan_id !== null) {
                $subAttrs['scheduled_plan_id'] = null;
            }
            $sub->update($subAttrs);

            return [
                'closed' => true,
                'invoice' => $invoice,
                'subscription' => $sub,
                'switched_plan' => $switchedPlan,
            ];
        });

        $sub = $result['subscription'] ?? null;
        if (! $result['closed'] || $sub === null) {
            return $result;
        }

        // 配額重置:use:* key 以 period_start 命名,period_start 一變即換新 key(舊的自然過期)。
        // 同時刷新 ent 快照(period / status 變了)。
        $this->entitlements->refreshSubscription($sub);
        $member = $sub->member;

        if ($result['converted'] ?? false) {
            AuditLogger::record('subscription.trial_converted', $sub, [
                'trial_ended_at' => $sub->trial_ended_at?->toIso8601ZuluString(),
            ], $actorId);
            if ($member !== null) {
                ActivityLogger::record($member, 'subscription', '試用結束,已轉為正式訂閱', [], $actorId);
                NotificationService::notifyMember($member, 'subscription.trial_converted', '試用結束,已轉為正式訂閱', [
                    '您的試用期已結束,訂閱已自動轉為正式方案,服務不中斷。',
                    '試用期間的用量不計費;自本期起依方案月費與用量計費。',
                ]);
            }

            return $result;
        }

        if ($result['canceled_at_end'] ?? false) {
            AuditLogger::record('subscription.cancel_at_period_end_completed', $sub, [
                'invoice_id' => $result['invoice']?->id,
            ], $actorId);
            if ($member !== null) {
                ActivityLogger::record($member, 'subscription', '本期到期,訂閱已依約終止', [], $actorId);
                NotificationService::notifyMember($member, 'subscription.canceled', '您的訂閱已於期末終止', [
                    '您預約於本期結束後取消的訂閱現已終止,不會再進行下期扣款。',
                ]);
            }

            return $result;
        }

        if (isset($result['switched_plan'])) {
            AuditLogger::record('subscription.scheduled_plan_applied', $sub, $result['switched_plan'], $actorId);
            if ($member !== null) {
                ActivityLogger::record(
                    $member,
                    'subscription',
                    "預約降級生效:方案 #{$result['switched_plan']['from']} → #{$result['switched_plan']['to']}",
                    $result['switched_plan'],
                    $actorId,
                );
            }
        }

        $invoice = $result['invoice'];
        if ($invoice !== null) {
            AuditLogger::record('subscription.close_period', $sub, [
                'invoice_id' => $invoice->id,
                'total' => $invoice->total_amount,
            ], $actorId);

            if ($member !== null) {
                ActivityLogger::record(
                    $member,
                    'billing',
                    "關帳:invoice #{$invoice->id}(合計 {$invoice->currency} {$invoice->total_amount})",
                    ['invoice_id' => $invoice->id],
                    $actorId,
                );
            }
        }

        // 剛開的帳單是 draft,不算欠費(客戶還沒收到);這裡只負責「先前欠費、現在已付清」的復權。
        $this->evaluateDunning($sub);

        return $result;
    }

    /**
     * 單筆訂閱催繳評估(dunning,CONTRACTS §6.4)。依「有無未付帳單」+ 寬限期決定狀態:
     *   - 未付 = **已開立(issued)**的帳單。draft 是管理員還沒開給客戶的帳,客戶沒收到帳單就被停權說不過去。
     *   - 無未付,但先前欠費(delinquent_at 有值)→ 付清復權:恢復 active、清 delinquent_at。
     *   - 有未付:最舊一張的 `issued_at + 寬限` 已過 → suspended(api 立即擋);寬限內 → past_due(api 仍可用)。
     * canceled 訂閱不進催繳。只有「催繳造成的」停權(delinquent_at 有值)才會自動復權,
     * 管理員手動 suspend(delinquent_at 為 null)不受影響。
     */
    public function evaluateDunning(Subscription $subscription): void
    {
        if ($subscription->status === 'canceled') {
            return;
        }

        $member = $subscription->member;

        // 寬限從「開給客戶那一刻」起算;沒有 issued_at 的舊資料退回期末。
        $oldest = $subscription->invoices()
            ->where('status', 'issued')
            ->get()
            ->sortBy(fn (Invoice $invoice) => ($invoice->issued_at ?? $invoice->period_end)->getTimestamp())
            ->first();

        // 付清 → 若曾欠費則復權。
        if ($oldest === null) {
            if ($subscription->delinquent_at !== null) {
                $subscription->update(['status' => 'active', 'delinquent_at' => null]);
                $this->entitlements->refreshSubscription($subscription);
                AuditLogger::record('subscription.dunning_restore', $subscription, [], null);
                if ($member !== null) {
                    ActivityLogger::record($member, 'billing', '欠費付清,訂閱自動恢復生效');
                    NotificationService::notifyMember($member, 'subscription.restored', '訂閱已恢復生效', [
                        '感謝您完成付款,您的訂閱已自動恢復生效,服務可正常使用。',
                    ]);
                }
            }

            return;
        }

        $grace = (int) config('services.billing.dunning_grace_days', 7);
        $dueFrom = ($oldest->issued_at ?? $oldest->period_end)->copy();
        $overdue = Carbon::now()->gte($dueFrom->copy()->addDays($grace));
        $target = $overdue ? 'suspended' : 'past_due';

        // 已在目標狀態且已標記 → 無變化。
        if ($subscription->status === $target && $subscription->delinquent_at !== null) {
            return;
        }

        $subscription->update([
            'status' => $target,
            'delinquent_at' => $subscription->delinquent_at ?? Carbon::now(),
        ]);
        // past_due 在快照仍視為 live(api 可用);suspended → 清快照擋 api。
        $this->entitlements->refreshSubscription($subscription);

        $action = $overdue ? 'subscription.dunning_suspend' : 'subscription.dunning_pastdue';
        $summary = $overdue ? '欠費逾寬限,自動停權' : '帳單未付,轉為 past_due';
        $meta = [
            'invoice_id' => $oldest->id,
            'issued_at' => $dueFrom->toIso8601ZuluString(),
            'grace_days' => $grace,
        ];
        AuditLogger::record($action, $subscription, $meta, null);

        if ($member === null) {
            return;
        }
        ActivityLogger::record($member, 'billing', $summary);
        NotificationService::notifyMember(
            $member,
            $action,
            $overdue ? '訂閱已因逾期未付款而暫停' : '您有帳單尚未付款',
            $overdue
                ? ['您的帳單已逾期未付,訂閱服務已暫停。請盡快完成付款以恢復服務。']
                : [
                    '您有一張帳單尚未付款,請盡快完成付款,以免服務中斷。',
                    "付款期限:{$dueFrom->copy()->addDays($grace)->toDateString()}",
                ],
            $meta,
        );
    }

    /**
     * 全庫催繳掃描(每日排程 billing:dunning)。撈「有已開立未付帳單」或「已標記欠費」的非取消訂閱,
     * 逐筆 evaluateDunning(寬限到期即升級停權;付清即復權)。回傳評估筆數。
     */
    public function runDunning(): int
    {
        $ids = Subscription::query()
            ->where('status', '!=', 'canceled')
            ->where(function ($q): void {
                $q->whereNotNull('delinquent_at')
                    ->orWhereHas('invoices', fn ($i) => $i->where('status', 'issued'));
            })
            ->orderBy('id')
            ->pluck('id');

        foreach ($ids as $id) {
            $sub = Subscription::query()->find((int) $id);
            if ($sub !== null) {
                $this->evaluateDunning($sub);
            }
        }

        return $ids->count();
    }

    /**
     * 自動關帳(§6.1):撈 current_period_end <= now 且 status ∈ (active, past_due, trialing) 的訂閱,
     * 逐筆關帳;單筆若積欠多期,一次補關到追平(上限 24 期防無限)。
     * trialing 到期會先轉正式(不開帳),同一輪若之後的期間也已到期,照常補關。
     *
     * @return int 開出的 invoice 張數(試用轉正不算)
     */
    public function closeDue(): int
    {
        $ids = Subscription::query()
            ->whereIn('status', ['active', 'past_due', 'trialing'])
            ->where('current_period_end', '<=', Carbon::now())
            ->orderBy('id')
            ->pluck('id');

        $count = 0;

        foreach ($ids as $id) {
            $guard = 0;
            do {
                $sub = Subscription::query()->find((int) $id);
                if ($sub === null) {
                    break;
                }
                $result = $this->closePeriod($sub);
                $closed = $result['closed'];
                if ($closed && $result['invoice'] !== null) {
                    $count++;
                }
            } while ($closed && ++$guard < 24);
        }

        return $count;
    }

    /**
     * 本期超量總額(§6.2 step2)。每 feature:overage_units = max(0, used - included_quota);
     * blocks = ceil(overage_units / block_size);fee += blocks * overage_unit_price。
     * included_quota null = 無限內含 → 無超量;overage_unit_price null = 硬上限(api 端已擋)→ 跳過。
     *
     * 金額以 BigDecimal 累加(overage_unit_price 是 DECIMAL(12,6),float 乘加會累積誤差),
     * 最後才 toScale(2) 落地成帳單金額。
     */
    private function overageAmount(Subscription $sub, Plan $plan): BigDecimal
    {
        // 上一張帳單的開出時間:用來把「遲到」的回報撿回來(P2-4)。
        $lastInvoiceAt = Invoice::where('subscription_id', $sub->id)->max('created_at');

        $used = UsageRecord::query()
            ->where('subscription_id', $sub->id)
            ->where('status', 'success')
            ->where('occurred_at', '<', $sub->current_period_end)
            // api 的回報可能在上一期關帳之後才寫進來(dbap 停機、批次重送)。那些紀錄的 occurred_at
            // 落在已關的期間,卻沒進過任何一張帳單 → 併入本期,否則永遠不會被計費。
            // 還沒開過任何帳單時不設下界:期間之前的用量本來就還沒結算過。
            ->when($lastInvoiceAt !== null, fn ($q) => $q->where(fn ($w) => $w
                ->where('occurred_at', '>=', $sub->current_period_start)
                ->orWhere('created_at', '>', $lastInvoiceAt)))
            // 試用期的用量永遠不計費(不論何時送達)。
            ->when($sub->trial_ended_at !== null, fn ($q) => $q->where('occurred_at', '>=', $sub->trial_ended_at))
            ->selectRaw('feature_id, sum(units) as units')
            ->groupBy('feature_id')
            ->pluck('units', 'feature_id');

        $fee = BigDecimal::zero();

        foreach ($plan->planFeatureQuotas as $quota) {
            $fee = $fee->plus(OverageCalculator::fee($quota, (int) ($used[$quota->feature_id] ?? 0)));
        }

        return $fee->toScale(2, RoundingMode::HalfUp);
    }
}
