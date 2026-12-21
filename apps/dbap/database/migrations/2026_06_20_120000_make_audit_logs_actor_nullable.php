<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// 系統事件(排程關帳 billing:close-due)沒有登入 agent → audit_logs.actor_id 需可 null。
// 由 restrictOnDelete 改 nullOnDelete:agent 刪除時保留稽核紀錄。
// BREAK-GLASS: NOT NULL → nullable 是放寬型別(不會截斷資料),舊版程式碼在新 schema 上照跑;
// 唯一代價是 ALTER 期間鎖表,已在既有小表(數千列)上執行完畢。/ maintainer / 2026-06-20
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('audit_logs', function (Blueprint $table) {
            $table->dropForeign(['actor_id']);
            $table->foreignId('actor_id')->nullable()->change();
            $table->foreign('actor_id')->references('id')->on('agents')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('audit_logs', function (Blueprint $table) {
            $table->dropForeign(['actor_id']);
            $table->foreignId('actor_id')->nullable(false)->change();
            $table->foreign('actor_id')->references('id')->on('agents')->restrictOnDelete();
        });
    }
};
