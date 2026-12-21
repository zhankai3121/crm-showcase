<?php

namespace App\Services\Payment;

use App\Models\Invoice;
use App\Services\ActivityLogger;
use App\Services\AuditLogger;
use Brick\Math\BigDecimal;

/**
 * 假電子發票自動開號、作廢與折讓模擬(僅在 PAYMENT_MOCK_ENABLED + PAYMENT_MOCK_EINVOICE_AUTO_ISSUE 啟用時作用)。
 *   - 開立:MK + 8 碼數字(einvoice_status = issued)
 *   - 全額退款:發票作廢(einvoice_status = voided)
 *   - 部分退款:開立折讓單 AL + 8 碼數字(einvoice_status = credited)
 */
class MockEInvoiceService
{
    public function issueIfEnabled(Invoice $invoice): ?string
    {
        if ($invoice->einvoice_number !== null && $invoice->einvoice_number !== '') {
            if ($invoice->einvoice_status === 'none') {
                $invoice->update(['einvoice_status' => 'issued']);
            }

            return $invoice->einvoice_number;
        }

        if (! (bool) config('payment.mock.enabled', false)
            || ! (bool) config('payment.mock.einvoice_auto_issue', true)) {
            return null;
        }

        $number = $this->generateUniqueNumber('MK', 'einvoice_number');
        $invoice->update([
            'einvoice_number' => $number,
            'einvoice_status' => 'issued',
        ]);

        AuditLogger::record('invoice.mock_einvoice_issued', $invoice, [
            'einvoice_number' => $number,
        ]);

        $invoice->loadMissing('subscription.member');
        if ($member = $invoice->subscription?->member) {
            ActivityLogger::record(
                $member,
                'billing',
                "開立假電子發票 {$number}(帳單 #{$invoice->id})",
                ['invoice_id' => $invoice->id, 'einvoice_number' => $number],
            );
        }

        return $number;
    }

    /**
     * 退款連動電子發票狀態:全額退且尚無折讓 → 作廢(voided);部分退或已折讓 → 開立折讓單(credited)。
     *
     * @return array{einvoice_status: string, allowance_number: ?string}
     */
    public function handleRefund(Invoice $invoice, BigDecimal $refundAmount, bool $isFullTotalRefund): array
    {
        if ($invoice->einvoice_number === null || $invoice->einvoice_number === '') {
            return ['einvoice_status' => $invoice->einvoice_status, 'allowance_number' => $invoice->einvoice_allowance_number];
        }

        // 一次全額退(且先前沒開過折讓)→ 當期發票作廢;否則走折讓單。
        if ($isFullTotalRefund && $invoice->einvoice_allowance_number === null) {
            $invoice->update(['einvoice_status' => 'voided']);

            AuditLogger::record('invoice.mock_einvoice_voided', $invoice, [
                'einvoice_number' => $invoice->einvoice_number,
                'refund_amount' => (string) $refundAmount,
            ]);

            return ['einvoice_status' => 'voided', 'allowance_number' => null];
        }

        $allowance = $invoice->einvoice_allowance_number ?? $this->generateUniqueNumber('AL', 'einvoice_allowance_number');
        $invoice->update([
            'einvoice_status' => 'credited',
            'einvoice_allowance_number' => $allowance,
        ]);

        AuditLogger::record('invoice.mock_einvoice_credited', $invoice, [
            'einvoice_number' => $invoice->einvoice_number,
            'allowance_number' => $allowance,
            'refund_amount' => (string) $refundAmount,
        ]);

        return ['einvoice_status' => 'credited', 'allowance_number' => $allowance];
    }

    private function generateUniqueNumber(string $prefix, string $column): string
    {
        for ($i = 0; $i < 10; $i++) {
            $candidate = $prefix.str_pad((string) random_int(0, 99999999), 8, '0', STR_PAD_LEFT);
            if (! Invoice::where($column, $candidate)->exists()) {
                return $candidate;
            }
        }

        return $prefix.substr((string) time(), -8);
    }
}
