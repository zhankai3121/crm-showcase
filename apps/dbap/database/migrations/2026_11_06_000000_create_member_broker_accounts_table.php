<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// 會員 ↔ broker 身分(Google 登入)的綁定。CONTRACTS §1 member_broker_accounts。
// 只存 broker 的 sub(不存 email / 名字):會員資料的權威仍是 members 表。
// 一個會員最多綁一個身分、一個身分最多綁一個會員 → 兩欄都 unique。
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('member_broker_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('member_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('sub')->unique();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('member_broker_accounts');
    }
};
