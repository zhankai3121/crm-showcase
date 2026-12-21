<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// 超量上限(#5):included_quota 之上「還能再超量」的單位數。
// null = 不設上限(允許超量時無限,維持舊行為);硬上限 = included_quota + overage_cap。
// 只有在 overage_unit_price 非 null(允許超量)時才有意義。api 以 units 硬擋(見快照 overage_cap)。
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('plan_feature_quotas', function (Blueprint $table) {
            $table->unsignedBigInteger('overage_cap')->nullable()->after('overage_block_size');
        });
    }

    public function down(): void
    {
        Schema::table('plan_feature_quotas', function (Blueprint $table) {
            $table->dropColumn('overage_cap');
        });
    }
};
