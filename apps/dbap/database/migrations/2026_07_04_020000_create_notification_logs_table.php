<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// 發信紀錄(#11 notifications)。CONTRACTS §1 notification_logs。
// 每筆 = 一封寄給會員的通知(目前 channel = email),記結果供後台查詢 / 重發判斷。
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('notification_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('member_id')->nullable()->constrained('members')->nullOnDelete();
            $table->string('email');                                  // 寄送當下的收件地址(去正規化,會員改信箱也留痕)
            $table->string('channel')->default('email');
            $table->string('event');                                  // e.g. invoice.issued / subscription.dunning_suspend
            $table->string('subject');
            $table->enum('status', ['sent', 'failed']);
            $table->text('error')->nullable();
            $table->json('meta')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();

            $table->index(['member_id', 'created_at']);
            $table->index('event');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notification_logs');
    }
};
