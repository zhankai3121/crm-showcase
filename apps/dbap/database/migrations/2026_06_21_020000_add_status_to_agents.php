<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// 子管理員停用機制:不硬刪(稽核 actor FK restrict),改用 status。disabled = 擋登入 + 撤銷 token。
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agents', function (Blueprint $table) {
            $table->string('status', 16)->default('active')->after('must_change_credentials');
        });
    }

    public function down(): void
    {
        Schema::table('agents', function (Blueprint $table) {
            $table->dropColumn('status');
        });
    }
};
