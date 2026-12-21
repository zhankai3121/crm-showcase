<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// 方案 / 訂閱層級。CONTRACTS §1 plans。金額用 DECIMAL + currency(鐵則6)。
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('plans', function (Blueprint $table) {
            $table->id();
            $table->string('code')->unique();                  // basic / pro
            $table->string('name');
            $table->decimal('price_monthly', 12, 2);           // 月費,搭配 currency
            $table->string('currency', 3)->default('TWD');     // ISO 4217,多幣別
            $table->enum('status', ['active', 'archived'])->default('active');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('plans');
    }
};
