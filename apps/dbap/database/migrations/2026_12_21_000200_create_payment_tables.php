<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// 金流結帳單(payment_transactions)與 Webhook 冪等紀錄表(payment_webhook_events)。
// 設計對齊綠界 / 藍新通用結構:現在給 mock driver 用,日後接真金流直接沿用,不改表。
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_transactions', function (Blueprint $table): void {
            $table->id();
            $table->string('merchant_trade_no', 64)->unique();
            $table->enum('gateway', ['ecpay', 'newebpay', 'mock'])->default('mock');
            $table->enum('type', ['subscribe', 'invoice_pay', 'recurring']);
            $table->enum('status', ['pending', 'paid', 'failed', 'canceled'])->default('pending');
            $table->foreignId('member_id')->constrained('members')->cascadeOnDelete();
            $table->foreignId('plan_id')->nullable()->constrained('plans')->nullOnDelete();
            $table->foreignId('subscription_id')->nullable()->constrained('subscriptions')->nullOnDelete();
            $table->foreignId('invoice_id')->nullable()->constrained('invoices')->nullOnDelete();
            $table->decimal('amount', 12, 2);
            $table->string('currency', 10)->default('TWD');
            $table->string('gateway_trade_no', 128)->nullable()->unique();
            $table->string('gateway_subscription_ref', 128)->nullable();
            $table->string('failure_reason', 255)->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->json('meta')->nullable();
            $table->timestamps();

            $table->index(['member_id', 'created_at']);
            $table->index(['subscription_id', 'status']);
            $table->index(['invoice_id', 'status']);
        });

        DB::statement('ALTER TABLE payment_transactions ADD CONSTRAINT ck_payment_transactions_amount_nonneg CHECK (amount >= 0)');

        Schema::create('payment_webhook_events', function (Blueprint $table): void {
            $table->id();
            $table->string('gateway', 32);
            $table->string('event_id', 128);
            $table->string('event_type', 64);
            $table->string('merchant_trade_no', 64)->nullable();
            $table->boolean('signature_valid')->default(false);
            $table->enum('status', ['processed', 'ignored_duplicate', 'rejected_signature', 'failed']);
            $table->json('payload');
            $table->text('error')->nullable();
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();

            // 同一閘道同一事件編號 DB 層唯一:重送 Webhook 絕不會重複入帳。
            $table->unique(['gateway', 'event_id']);
            $table->index(['merchant_trade_no', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_webhook_events');
        Schema::dropIfExists('payment_transactions');
    }
};
