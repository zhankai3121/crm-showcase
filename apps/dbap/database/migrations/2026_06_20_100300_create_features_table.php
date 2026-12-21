<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// 功能 / 整合 註冊表(通用,可插拔)。CONTRACTS §1 features / §2.3。
// manifest 由 api 同步來;首次同步前可為 null。
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('features', function (Blueprint $table) {
            $table->id();
            $table->string('code')->unique();                  // 模組代碼(每個外部 API 整合一個 feature)
            $table->string('name');
            $table->enum('unit', ['characters', 'minutes', 'requests', 'one_time']);
            $table->enum('mode', ['sync', 'async']);
            $table->enum('status', ['active', 'disabled', 'beta'])->default('active');
            $table->json('manifest')->nullable();              // version / input/output schema / cost_weight
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('features');
    }
};
