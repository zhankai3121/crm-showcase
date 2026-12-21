<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// 用量明細(計費 source of truth)。CONTRACTS §1 usage_records / §2.2。
// idempotency_key 唯一 → 防重複計入。失敗(status=failed)預設不計費但留紀錄(鐵則5)。
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('usage_records', function (Blueprint $table) {
            $table->id();
            $table->foreignId('api_key_id')->constrained('api_keys')->restrictOnDelete();
            $table->foreignId('subscription_id')->constrained('subscriptions')->restrictOnDelete();
            $table->foreignId('feature_id')->constrained('features')->restrictOnDelete();
            $table->unsignedBigInteger('units');               // 字數或秒數
            $table->enum('status', ['success', 'failed'])->default('success');
            $table->string('external_ref')->nullable();        // 外部 API 的 request/job id
            $table->string('idempotency_key')->unique();       // api 產生,防重複計
            $table->timestamp('occurred_at');
            $table->timestamps();

            $table->index(['subscription_id', 'occurred_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('usage_records');
    }
};
