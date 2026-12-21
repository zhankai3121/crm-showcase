<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// API 金鑰到期日(D6)。null = 不過期。輪換時舊鑰設成「現在 + 寬限」,新舊並行一段時間
// 讓客戶換設定;到期後 api 回 401 api_key_expired(比 invalid_api_key 更能讓人知道要換什麼)。
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('api_keys', function (Blueprint $table) {
            $table->timestamp('expires_at')->nullable()->after('last_used_at');
        });
    }

    public function down(): void
    {
        Schema::table('api_keys', function (Blueprint $table) {
            $table->dropColumn('expires_at');
        });
    }
};
