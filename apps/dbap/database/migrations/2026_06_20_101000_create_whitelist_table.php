<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// IP 白名單(綁 api_key,可選)。CONTRACTS §1 whitelist。
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('whitelist', function (Blueprint $table) {
            $table->id();
            $table->foreignId('api_key_id')->constrained('api_keys')->cascadeOnDelete();
            $table->string('ip_cidr');
            $table->timestamps();

            $table->index('api_key_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('whitelist');
    }
};
