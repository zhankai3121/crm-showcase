<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// 會員時間軸 / 溝通紀錄。CONTRACTS §1 member_activities。客戶詳情頁「活動流」靠這張。
// actor_id null = 系統事件。
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('member_activities', function (Blueprint $table) {
            $table->id();
            $table->foreignId('member_id')->constrained('members')->cascadeOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('agents')->nullOnDelete();
            $table->enum('type', ['status_change', 'note', 'email', 'subscription', 'billing']);
            $table->string('summary');                         // 顯示用一行摘要
            $table->json('meta')->nullable();                  // 細節(舊值/新值等)
            $table->timestamps();

            $table->index(['member_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('member_activities');
    }
};
