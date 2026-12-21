<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// 訂閱。CONTRACTS §1 subscriptions。配額重置依 current_period_start(§6)。
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('subscriptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('member_id')->constrained('members')->cascadeOnDelete();
            $table->foreignId('plan_id')->constrained('plans')->restrictOnDelete();
            $table->enum('status', ['trialing', 'active', 'past_due', 'canceled', 'suspended'])->default('active');
            $table->timestamp('current_period_start');
            $table->timestamp('current_period_end');
            $table->enum('gateway', ['ecpay', 'newebpay', 'manual'])->default('manual');
            $table->string('gateway_subscription_ref')->nullable();   // 定期定額 ref
            $table->timestamp('canceled_at')->nullable();
            $table->timestamps();

            $table->index('member_id');
            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('subscriptions');
    }
};
