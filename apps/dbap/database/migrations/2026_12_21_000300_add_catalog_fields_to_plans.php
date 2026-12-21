<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// 方案上架目錄欄位:服務說明(description)與是否開放會員自助訂閱(is_public)。
// is_public 預設 true,向後相容既有 active 方案;私有/企業客製方案可設為 false 僅由後台指派。
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('plans', function (Blueprint $table): void {
            $table->text('description')->nullable()->after('name');
            $table->boolean('is_public')->default(true)->after('status');
        });
    }

    public function down(): void
    {
        Schema::table('plans', function (Blueprint $table): void {
            $table->dropColumn(['description', 'is_public']);
        });
    }
};
