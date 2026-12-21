<?php

namespace App\Support;

use App\Models\PlanFeatureQuota;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * 單一功能的超量計價公式(CONTRACTS §6.2 step 2)。關帳開帳單與會員端「本期預估」共用同一份,
 * 否則客戶看到的預估和帳單金額會因為兩份程式碼細節不同而對不上。
 *
 *   overage_units = min(max(0, used - included_quota), overage_cap)
 *   blocks        = ceil(overage_units / overage_block_size)
 *   fee           = blocks × overage_unit_price          (BigDecimal,不經 float)
 *
 * included_quota null = 無限內含;overage_unit_price null = 不允許超量(硬上限,api 端擋)→ 都是 0。
 */
final class OverageCalculator
{
    /** 可計費的超量單位數(已夾 overage_cap)。 */
    public static function units(PlanFeatureQuota $quota, int $used): int
    {
        if ($quota->included_quota === null || $quota->overage_unit_price === null) {
            return 0;
        }

        $units = max(0, $used - $quota->included_quota);
        // 超量上限(#5):api 已硬擋在 included + overage_cap,這裡再夾一次防禦,越界的用量不會被多計費。
        if ($quota->overage_cap !== null) {
            $units = min($units, $quota->overage_cap);
        }

        return $units;
    }

    /** 未四捨五入的超量費(累加多個功能後再由呼叫端 toScale)。 */
    public static function fee(PlanFeatureQuota $quota, int $used): BigDecimal
    {
        $units = self::units($quota, $used);
        if ($units <= 0 || $quota->overage_unit_price === null) {
            return BigDecimal::zero();
        }

        $blocks = intdiv($units + max(1, $quota->overage_block_size) - 1, max(1, $quota->overage_block_size));

        return BigDecimal::of($quota->overage_unit_price)->multipliedBy($blocks);
    }

    /** 顯示用:兩位小數。 */
    public static function display(BigDecimal $amount): string
    {
        return (string) $amount->toScale(2, RoundingMode::HalfUp);
    }
}
