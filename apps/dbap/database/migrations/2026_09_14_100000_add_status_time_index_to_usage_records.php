<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// 儀表板本月用量(status = success AND occurred_at >= 月初)與異常偵測的時間窗查詢,
// 既有索引都以 subscription_id / api_key_id 開頭,這類「跨全部訂閱、只看時間」的查詢用不上 → 全表掃。
// usage_records 是全庫長最快的表,這條要在它長大之前加。
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('usage_records', function (Blueprint $table) {
            $table->index(['status', 'occurred_at'], 'usage_status_time_idx');
        });
    }

    public function down(): void
    {
        Schema::table('usage_records', function (Blueprint $table) {
            $table->dropIndex('usage_status_time_idx');
        });
    }
};
