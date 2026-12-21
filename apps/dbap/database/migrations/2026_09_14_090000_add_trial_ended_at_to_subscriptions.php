<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// 試用轉正的時間點(= 試用期的結束邊界)。
// 試用期用量不計費:關帳聚合以它為下界,否則轉正後第一張帳單沒有「上一張帳單」可當邊界,
// 會把整段試用期的用量一起算進去(見 BillingService::overageAmount)。
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('subscriptions', function (Blueprint $table) {
            $table->timestamp('trial_ended_at')->nullable()->after('delinquent_at');
        });
    }

    public function down(): void
    {
        Schema::table('subscriptions', function (Blueprint $table) {
            $table->dropColumn('trial_ended_at');
        });
    }
};
