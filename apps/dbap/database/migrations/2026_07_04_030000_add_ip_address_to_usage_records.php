<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// usage_records 加來源 IP(api 回報帶入),供多來源異常偵測 multi_ip(#9)。
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('usage_records', function (Blueprint $table) {
            $table->string('ip_address', 45)->nullable()->after('external_ref');
            $table->index(['api_key_id', 'occurred_at', 'ip_address'], 'usage_key_time_ip_idx');
        });
    }

    public function down(): void
    {
        Schema::table('usage_records', function (Blueprint $table) {
            $table->dropIndex('usage_key_time_ip_idx');
            $table->dropColumn('ip_address');
        });
    }
};
