<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// 會員 / 客戶(CRM)。CONTRACTS §1 members。
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('members', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('company')->nullable();
            $table->enum('status', ['lead', 'active', 'suspended', 'churned'])->default('lead');
            $table->string('tax_id')->nullable();              // 統一編號(B2B 發票)
            $table->enum('invoice_type', ['b2c', 'b2b'])->default('b2c');
            $table->json('tags')->nullable();                  // 分群
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('members');
    }
};
