<?php

namespace Tests\Unit;

use App\Support\ProrationCalculator;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\TestCase as BasePhpUnitTestCase;

/** 期中升級按比例計價(Proration)純單元測試。 */
class ProrationCalculatorTest extends BasePhpUnitTestCase
{
    public function test_半個週期升級精確計算折抵與補差額(): void
    {
        $start = Carbon::parse('2026-06-01T00:00:00Z');
        $end = Carbon::parse('2026-07-01T00:00:00Z'); // 30 天
        $mid = Carbon::parse('2026-06-16T00:00:00Z'); // 剛好剩 15 天(50%)

        $res = ProrationCalculator::calculate('1000.00', '2400.00', $start, $end, $mid);

        $this->assertSame('500.00', $res['credit_amount']);
        $this->assertSame('1200.00', $res['new_period_cost']);
        $this->assertSame('700.00', $res['due_amount']);
        $this->assertSame(15, $res['remaining_days']);
    }

    public function test_三分之一剩餘期四捨五入至小數兩位(): void
    {
        $start = Carbon::parse('2026-06-01T00:00:00Z');
        $end = Carbon::parse('2026-07-01T00:00:00Z');
        $now = Carbon::parse('2026-06-21T00:00:00Z'); // 剩 10/30 = 1/3

        $res = ProrationCalculator::calculate('1000.00', '2000.00', $start, $end, $now);

        $this->assertSame('333.33', $res['credit_amount']);
        $this->assertSame('666.67', $res['new_period_cost']);
        $this->assertSame('333.33', $res['due_amount']);
    }

    public function test_降級或已過期時應補差額為零(): void
    {
        $start = Carbon::parse('2026-06-01T00:00:00Z');
        $end = Carbon::parse('2026-07-01T00:00:00Z');

        $downgrade = ProrationCalculator::calculate('2000.00', '1000.00', $start, $end, Carbon::parse('2026-06-10T00:00:00Z'));
        $this->assertSame('0.00', $downgrade['due_amount']);

        $expired = ProrationCalculator::calculate('1000.00', '2000.00', $start, $end, Carbon::parse('2026-07-05T00:00:00Z'));
        $this->assertSame('0.00', $expired['due_amount']);
    }
}
