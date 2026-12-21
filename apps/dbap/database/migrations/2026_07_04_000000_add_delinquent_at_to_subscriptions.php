<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// 催繳(dunning):標記訂閱進入欠費流程的時間。
// 非 null = 因欠費被系統轉 past_due/suspended(用以區分「催繳停權」與「管理員手動停權」,
// 只有前者在付清後自動復權)。付清 / 手動恢復時清為 null。
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('subscriptions', function (Blueprint $table) {
            $table->timestamp('delinquent_at')->nullable()->after('canceled_at');
        });
    }

    public function down(): void
    {
        Schema::table('subscriptions', function (Blueprint $table) {
            $table->dropColumn('delinquent_at');
        });
    }
};
