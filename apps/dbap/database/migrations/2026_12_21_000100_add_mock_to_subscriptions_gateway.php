<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// 在 subscriptions.gateway 尾端新增 'mock'(MySQL 8 尾端擴充 ENUM 為向後相容的 metadata 操作)。
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("ALTER TABLE subscriptions MODIFY COLUMN gateway ENUM('ecpay', 'newebpay', 'manual', 'mock') NOT NULL DEFAULT 'manual'");
    }

    public function down(): void
    {
        DB::statement("UPDATE subscriptions SET gateway = 'manual' WHERE gateway = 'mock'");
        DB::statement("ALTER TABLE subscriptions MODIFY COLUMN gateway ENUM('ecpay', 'newebpay', 'manual') NOT NULL DEFAULT 'manual'");
    }
};
