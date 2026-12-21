<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// 帳單 / 發票。CONTRACTS §1 invoices / §6。唯一鍵 (subscription_id, period_start) 防同期重開。
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('invoices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('subscription_id')->constrained('subscriptions')->cascadeOnDelete();
            $table->timestamp('period_start');
            $table->timestamp('period_end');
            $table->decimal('flat_amount', 12, 2)->default(0);      // 月費
            $table->decimal('overage_amount', 12, 2)->default(0);   // 超量
            $table->decimal('total_amount', 12, 2)->default(0);     // 合計
            $table->string('currency', 3)->default('TWD');
            $table->enum('status', ['draft', 'issued', 'paid', 'void'])->default('draft');
            $table->string('gateway_invoice_ref')->nullable();
            $table->string('einvoice_number')->nullable();          // 電子發票號碼
            $table->timestamp('issued_at')->nullable();
            $table->timestamps();

            $table->unique(['subscription_id', 'period_start']);    // 冪等:防同期重開
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('invoices');
    }
};
