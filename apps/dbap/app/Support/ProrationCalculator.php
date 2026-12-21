<?php

namespace App\Support;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Carbon;

/**
 * 期中升級按比例計價(Proration)純計算器(鐵則6:全程 BigDecimal,絕不用 float)。
 *
 * 規則:
 *   - 剩餘比例 = remaining_seconds / total_seconds(夾在 [0, 1])
 *   - 原方案未使用折抵 credit = currentPrice × 剩餘比例
 *   - 新方案剩餘期間費用 newCost = targetPrice × 剩餘比例
 *   - 應補差額 due = max(0, newCost - credit),四捨五入至小數第 2 位(HalfUp)
 */
final class ProrationCalculator
{
    /**
     * @return array{
     *   credit_amount: string,
     *   new_period_cost: string,
     *   due_amount: string,
     *   remaining_seconds: int,
     *   total_seconds: int,
     *   remaining_days: int,
     *   total_days: int
     * }
     */
    public static function calculate(
        string $currentPriceMonthly,
        string $targetPriceMonthly,
        Carbon $periodStart,
        Carbon $periodEnd,
        ?Carbon $now = null,
    ): array {
        $now ??= Carbon::now();

        $totalSeconds = max(1, (int) $periodStart->diffInSeconds($periodEnd, false));
        $remainingSeconds = max(0, min($totalSeconds, (int) $now->diffInSeconds($periodEnd, false)));

        $current = BigDecimal::of($currentPriceMonthly);
        $target = BigDecimal::of($targetPriceMonthly);
        $num = BigDecimal::of($remainingSeconds);
        $den = BigDecimal::of($totalSeconds);

        // 先乘後除以 8 位小數保留精度,最後統一 HalfUp 至 2 位落地。
        $creditRaw = $current->multipliedBy($num)->dividedBy($den, 8, RoundingMode::HalfUp);
        $newCostRaw = $target->multipliedBy($num)->dividedBy($den, 8, RoundingMode::HalfUp);
        $diffRaw = $newCostRaw->minus($creditRaw);
        $dueRaw = $diffRaw->isNegative() ? BigDecimal::zero() : $diffRaw;

        return [
            'credit_amount' => (string) $creditRaw->toScale(2, RoundingMode::HalfUp),
            'new_period_cost' => (string) $newCostRaw->toScale(2, RoundingMode::HalfUp),
            'due_amount' => (string) $dueRaw->toScale(2, RoundingMode::HalfUp),
            'remaining_seconds' => $remainingSeconds,
            'total_seconds' => $totalSeconds,
            'remaining_days' => (int) ceil($remainingSeconds / 86400),
            'total_days' => max(1, (int) round($totalSeconds / 86400)),
        ];
    }
}
