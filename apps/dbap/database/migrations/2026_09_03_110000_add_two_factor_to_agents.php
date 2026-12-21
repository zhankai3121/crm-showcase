<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 後台帳號的兩步驟驗證(07-資安 C2.2:「後台無 2FA」是最常被點名的高風險缺口)。
 *
 * 三個欄位都可為 null:未啟用的帳號就是三個 null。secret 與 recovery codes 以
 * APP_KEY 加密後存(encrypted cast)——資料庫備份或快照外洩時,拿到的不是可用的種子。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agents', function (Blueprint $table): void {
            $table->text('totp_secret')->nullable()->after('password');
            $table->timestamp('totp_confirmed_at')->nullable()->after('totp_secret');
            $table->text('totp_recovery_codes')->nullable()->after('totp_confirmed_at');
        });
    }

    public function down(): void
    {
        Schema::table('agents', function (Blueprint $table): void {
            // BREAK-GLASS: 這是新欄位的回滾;欄位在上一版程式碼裡不存在,移除不會讓舊版壞掉。
            $table->dropColumn(['totp_secret', 'totp_confirmed_at', 'totp_recovery_codes']);
        });
    }
};
