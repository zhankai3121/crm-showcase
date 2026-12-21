<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Invoice;
use App\Services\ActivityLogger;
use App\Services\AuditLogger;
use App\Services\BillingService;
use App\Services\NotificationService;
use App\Services\Payment\MockEInvoiceService;
use App\Support\Pagination;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * 帳單 / 發票(REQUIREMENTS §5 計費與發票,MVP)。
 * 檢視每期(flat + 超量 + 合計);手動開立 / 標記已付 / 作廢 / 退款與發票作廢折讓。
 * 帳單由 BillingService 關帳產生(draft);本控制器只管狀態流轉。
 */
class InvoiceController extends Controller
{
    public function __construct(
        private readonly BillingService $billing,
        private readonly MockEInvoiceService $einvoice,
    ) {}

    /** GET /admin/invoices?subscription_id=&status=&member_id= */
    public function index(Request $request): JsonResponse
    {
        $invoices = Invoice::query()
            ->with(['subscription:id,member_id,plan_id', 'subscription.member:id,name,email'])
            ->when($request->integer('subscription_id'), fn ($q, $id) => $q->where('subscription_id', $id))
            ->when($request->string('status')->toString(), fn ($q, $s) => $q->where('status', $s))
            ->when($request->integer('member_id'), fn ($q, $id) => $q->whereHas('subscription', fn ($s) => $s->where('member_id', $id)))
            ->latest('period_start')
            ->paginate(Pagination::perPage($request, 20));

        return response()->json($invoices);
    }

    /** GET /admin/invoices/{invoice} */
    public function show(Invoice $invoice): JsonResponse
    {
        return response()->json($invoice->load(['subscription.member', 'subscription.plan']));
    }

    /** POST /admin/invoices/{invoice}/issue — draft → issued(可帶電子發票號碼)。 */
    public function issue(Request $request, Invoice $invoice): JsonResponse
    {
        if ($invoice->status !== 'draft') {
            return response()->json(['message' => "只有 draft 可開立(目前 {$invoice->status})。"], 422);
        }

        $data = $request->validate([
            'einvoice_number' => ['nullable', 'string', 'max:50'],
        ]);

        $invoice->update([
            'status' => 'issued',
            'issued_at' => Carbon::now(),
            'einvoice_number' => $data['einvoice_number'] ?? $invoice->einvoice_number,
            'einvoice_status' => ($data['einvoice_number'] ?? $invoice->einvoice_number) ? 'issued' : $invoice->einvoice_status,
        ]);

        $this->trail($invoice, 'invoice.issue', '開立帳單');

        $invoice->loadMissing('subscription.member');
        if ($member = $invoice->subscription?->member) {
            $period = $invoice->period_start->toDateString().' ~ '.$invoice->period_end->toDateString();
            NotificationService::notifyMember($member, 'invoice.issued', "帳單 #{$invoice->id} 已開立", array_values(array_filter([
                "您有一張新帳單已開立(期間 {$period})。",
                "應付金額:{$invoice->currency} {$invoice->total_amount}",
                $invoice->einvoice_number ? "電子發票號碼:{$invoice->einvoice_number}" : null,
            ])), ['invoice_id' => $invoice->id]);
        }

        return response()->json($invoice);
    }

    /** POST /admin/invoices/{invoice}/pay — 標記已付。 */
    public function pay(Invoice $invoice): JsonResponse
    {
        if (! in_array($invoice->status, ['issued', 'draft'], true)) {
            return response()->json(['message' => "無法標付(目前 {$invoice->status})。"], 422);
        }

        // 直接標付 draft(沒先 issue)時補上 issued_at,否則儀表板營收(以 issued_at 為基準)會漏算此筆。
        $invoice->update([
            'status' => 'paid',
            'issued_at' => $invoice->issued_at ?? Carbon::now(),
        ]);
        $this->trail($invoice, 'invoice.pay', '標記帳單已付');

        // 付款後重評催繳:此訂閱若已無未付帳單且先前欠費 → 自動復權。
        if ($subscription = $invoice->subscription) {
            $this->billing->evaluateDunning($subscription);
        }

        return response()->json($invoice);
    }

    /** POST /admin/invoices/{invoice}/void — 作廢。 */
    public function void(Invoice $invoice): JsonResponse
    {
        if ($invoice->status === 'paid') {
            return response()->json(['message' => '已付款的帳單不可作廢。'], 422);
        }

        $invoice->update(['status' => 'void']);
        $this->trail($invoice, 'invoice.void', '作廢帳單');

        // 作廢 = 這筆不用收了:立刻重評催繳,否則因它停權的訂閱要等每日排程才復權(最長 24h)。
        if ($subscription = $invoice->subscription) {
            $this->billing->evaluateDunning($subscription);
        }

        return response()->json($invoice);
    }

    /**
     * POST /admin/invoices/{invoice}/refund — 全額或部分退款,並連動假電子發票作廢 / 開立折讓單。
     * 維持 DB 不變量:total_amount 不改負數,以 refunded_amount(CHECK 0 <= refunded <= total)記錄。
     */
    public function refund(Request $request, Invoice $invoice): JsonResponse
    {
        if ($invoice->status !== 'paid') {
            return response()->json(['message' => '只有已付款(paid)的帳單可以辦理退款。'], 422);
        }

        $data = $request->validate([
            'amount' => ['nullable', 'numeric', 'gt:0'],
            'reason' => ['required', 'string', 'max:255'],
        ]);

        /** @var array{ok: false, message: string}|array{ok: true, invoice: Invoice, refunded_this_time: string, einvoice: array{einvoice_status: string, allowance_number: ?string}} $outcome */
        $outcome = DB::transaction(function () use ($invoice, $data): array {
            $locked = Invoice::query()->lockForUpdate()->findOrFail($invoice->id);
            $total = BigDecimal::of($locked->total_amount);
            $already = BigDecimal::of($locked->refunded_amount);
            $remaining = $total->minus($already);

            if (! $remaining->isPositive()) {
                return ['ok' => false, 'message' => '此帳單已全額退款,沒有可退餘額。'];
            }

            $refundAmount = isset($data['amount'])
                ? BigDecimal::of((string) $data['amount'])->toScale(2, RoundingMode::HalfUp)
                : $remaining->toScale(2, RoundingMode::HalfUp);

            if ($refundAmount->isGreaterThan($remaining)) {
                return ['ok' => false, 'message' => "退款金額不可超過可退餘額({$locked->currency} {$remaining})。"];
            }

            $newRefunded = $already->plus($refundAmount)->toScale(2, RoundingMode::HalfUp);
            $isFullSingleRefund = $already->isZero() && $newRefunded->compareTo($total) === 0;

            $locked->update([
                'refunded_amount' => (string) $newRefunded,
                'refunded_at' => Carbon::now(),
                'refund_reason' => trim((string) $data['reason']),
            ]);

            $einvoiceResult = $this->einvoice->handleRefund($locked, $refundAmount, $isFullSingleRefund);

            return [
                'ok' => true,
                'invoice' => $locked->refresh(),
                'refunded_this_time' => (string) $refundAmount,
                'einvoice' => $einvoiceResult,
            ];
        });

        if (! $outcome['ok']) {
            return response()->json(['message' => $outcome['message']], 422);
        }

        $updated = $outcome['invoice'];
        $refundedThisTime = $outcome['refunded_this_time'];

        AuditLogger::record('invoice.refund', $updated, [
            'refunded_this_time' => $refundedThisTime,
            'refunded_total' => $updated->refunded_amount,
            'reason' => $updated->refund_reason,
            'einvoice_status' => $updated->einvoice_status,
            'einvoice_allowance_number' => $updated->einvoice_allowance_number,
        ]);

        $updated->loadMissing('subscription.member');
        if ($member = $updated->subscription?->member) {
            ActivityLogger::record(
                $member,
                'billing',
                "帳單 #{$updated->id} 退款 {$updated->currency} {$refundedThisTime}({$updated->refund_reason})",
                ['invoice_id' => $updated->id, 'refunded_amount' => $refundedThisTime],
            );
            NotificationService::notifyMember(
                $member,
                'invoice.refunded',
                "帳單 #{$updated->id} 已辦理退款",
                array_values(array_filter([
                    "您的帳單 #{$updated->id} 已完成退款 {$updated->currency} {$refundedThisTime}。",
                    "退款原因:{$updated->refund_reason}",
                    $updated->einvoice_status === 'voided' ? "原電子發票 {$updated->einvoice_number} 已作廢。" : null,
                    $updated->einvoice_allowance_number ? "電子發票折讓單號:{$updated->einvoice_allowance_number}" : null,
                ])),
                ['invoice_id' => $updated->id],
            );
        }

        return response()->json($updated);
    }

    /** 留痕:audit + 會員 billing 活動。 */
    private function trail(Invoice $invoice, string $action, string $summary): void
    {
        AuditLogger::record($action, $invoice, ['status' => $invoice->status, 'total' => $invoice->total_amount]);

        $invoice->loadMissing('subscription.member');
        if ($member = $invoice->subscription?->member) {
            ActivityLogger::record($member, 'billing', "{$summary} #{$invoice->id}", ['invoice_id' => $invoice->id]);
        }
    }
}
