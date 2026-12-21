<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// 稽核變更詳情:記錄前後值(changes.old / changes.new)+ 來源 IP / User-Agent。
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('audit_logs', function (Blueprint $table) {
            $table->json('changes')->nullable()->after('meta');   // {old:{…}, new:{…}} 僅變動欄位
            $table->string('ip_address', 45)->nullable()->after('changes');
            $table->text('user_agent')->nullable()->after('ip_address');
        });
    }

    public function down(): void
    {
        Schema::table('audit_logs', function (Blueprint $table) {
            $table->dropColumn(['changes', 'ip_address', 'user_agent']);
        });
    }
};
