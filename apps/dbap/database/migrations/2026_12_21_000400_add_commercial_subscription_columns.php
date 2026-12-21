<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// 商用訂閱完整生命週期欄位(向後相容、全加法):
//   - subscriptions: 期末取消、排程降級、綁定卡片末四碼
//   - invoices: 退款金額(非負且 ≤ total_amount CHECK)、發票狀態(作廢/折讓)與折讓單號
//   - members: B2C 電子發票載具類型與載具條碼
//   - payment_transactions: type 尾端擴充 upgrade / card_update
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('subscriptions', function (Blueprint $table): void {
            $table->boolean('cancel_at_period_end')->default(false)->after('canceled_at');
            $table->foreignId('scheduled_plan_id')->nullable()->after('plan_id')->constrained('plans')->nullOnDelete();
            $table->string('card_brand', 32)->nullable()->after('gateway_subscription_ref');
            $table->string('card_last4', 4)->nullable()->after('card_brand');
            $table->string('card_exp', 7)->nullable()->after('card_last4');
        });

        Schema::table('invoices', function (Blueprint $table): void {
            $table->decimal('refunded_amount', 12, 2)->default(0)->after('total_amount');
            $table->timestamp('refunded_at')->nullable()->after('issued_at');
            $table->string('refund_reason', 255)->nullable()->after('refunded_at');
            $table->enum('einvoice_status', ['none', 'issued', 'voided', 'credited'])->default('none')->after('einvoice_number');
            $table->string('einvoice_allowance_number', 64)->nullable()->after('einvoice_status');
        });

        DB::statement('ALTER TABLE invoices ADD CONSTRAINT ck_invoices_refund_bounds CHECK (refunded_amount >= 0 AND refunded_amount <= total_amount)');

        Schema::table('members', function (Blueprint $table): void {
            $table->enum('carrier_type', ['none', 'mobile', 'natural_person', 'donate'])->default('none')->after('invoice_type');
            $table->string('carrier_code', 64)->nullable()->after('carrier_type');
        });

        DB::statement("ALTER TABLE payment_transactions MODIFY COLUMN type ENUM('subscribe', 'invoice_pay', 'recurring', 'upgrade', 'card_update') NOT NULL");
    }

    public function down(): void
    {
        DB::statement("UPDATE payment_transactions SET type = 'subscribe' WHERE type IN ('upgrade', 'card_update')");
        DB::statement("ALTER TABLE payment_transactions MODIFY COLUMN type ENUM('subscribe', 'invoice_pay', 'recurring') NOT NULL");

        Schema::table('members', function (Blueprint $table): void {
            $table->dropColumn(['carrier_type', 'carrier_code']);
        });

        DB::statement('ALTER TABLE invoices DROP CHECK ck_invoices_refund_bounds');
        Schema::table('invoices', function (Blueprint $table): void {
            $table->dropColumn(['refunded_amount', 'refunded_at', 'refund_reason', 'einvoice_status', 'einvoice_allowance_number']);
        });

        Schema::table('subscriptions', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('scheduled_plan_id');
            $table->dropColumn(['cancel_at_period_end', 'card_brand', 'card_last4', 'card_exp']);
        });
    }
};
