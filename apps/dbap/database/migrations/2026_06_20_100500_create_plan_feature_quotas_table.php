<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// 方案 ↔ 功能(存取 + 配額,混合計費核心)。CONTRACTS §1 plan_feature_quotas。
// 「此列存在」= 此方案允許此功能。included_quota null = 無限內含;overage_unit_price null = 不允許超量(硬上限)。
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('plan_feature_quotas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('plan_id')->constrained('plans')->cascadeOnDelete();
            $table->foreignId('feature_id')->constrained('features')->cascadeOnDelete();
            $table->unsignedBigInteger('included_quota')->nullable();        // 月費內含單位數;null = 無限
            $table->decimal('overage_unit_price', 12, 6)->nullable();        // 超量單價(每單位,可 < 1 分);null = 不允許超量
            $table->unsignedInteger('overage_block_size')->default(1);       // 超量以 N 單位計價
            $table->unsignedInteger('rate_limit_per_min')->nullable();
            $table->timestamps();

            $table->unique(['plan_id', 'feature_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('plan_feature_quotas');
    }
};
