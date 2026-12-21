<?php

namespace Tests\Unit;

use App\Models\PlanFeatureQuota;
use App\Support\OverageCalculator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * 超量公式(CONTRACTS §6.2)。關帳與會員端預估共用這一份——數字設計成手算可驗。
 * 不碰資料庫:公式是純函式,和 BillingOverageTest(真實關帳)互相印證。
 */
class OverageCalculatorTest extends TestCase
{
    /** @param  array<string, mixed>  $attrs */
    private function quota(array $attrs): PlanFeatureQuota
    {
        return (new PlanFeatureQuota)->forceFill([
            'included_quota' => 100,
            'overage_unit_price' => '2',
            'overage_block_size' => 1,
            'overage_cap' => null,
            ...$attrs,
        ]);
    }

    /** @return array<string, array{0: array<string, mixed>, 1: int, 2: int, 3: string}> */
    public static function cases(): array
    {
        return [
            '額度內' => [[], 100, 0, '0.00'],
            '超量 50 × 2' => [[], 150, 50, '100.00'],
            '區塊無條件進位:ceil(50/20)=3 × 5' => [['overage_block_size' => 20, 'overage_unit_price' => '5'], 150, 50, '15.00'],
            '剛好整除:40/20=2 × 5' => [['overage_block_size' => 20, 'overage_unit_price' => '5'], 140, 40, '10.00'],
            '超量上限夾住:cap 30' => [['overage_cap' => 30], 1000, 30, '60.00'],
            '無限內含' => [['included_quota' => null], 99999, 0, '0.00'],
            '不允許超量(硬上限)' => [['overage_unit_price' => null], 150, 0, '0.00'],
            '小數單價 0.000001 × 3 區塊 → 顯示 0.00' => [['overage_unit_price' => '0.000001', 'overage_block_size' => 20], 150, 50, '0.00'],
        ];
    }

    /** @param  array<string, mixed>  $attrs */
    #[DataProvider('cases')]
    public function test_超量計價(array $attrs, int $used, int $units, string $fee): void
    {
        $quota = $this->quota($attrs);

        $this->assertSame($units, OverageCalculator::units($quota, $used));
        $this->assertSame($fee, OverageCalculator::display(OverageCalculator::fee($quota, $used)));
    }

    public function test_未四捨五入的費用保留完整精度供累加(): void
    {
        $quota = $this->quota(['overage_unit_price' => '0.000001', 'overage_block_size' => 20]);

        $this->assertSame('0.000003', (string) OverageCalculator::fee($quota, 150));
    }
}
