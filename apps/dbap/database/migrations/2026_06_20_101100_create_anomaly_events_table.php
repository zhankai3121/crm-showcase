<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// 異常事件。CONTRACTS §1 anomaly_events。
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('anomaly_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('api_key_id')->nullable()->constrained('api_keys')->nullOnDelete();
            $table->enum('type', ['spike', 'multi_ip', 'high_error', 'geo']);
            $table->enum('severity', ['info', 'warning', 'critical'])->default('info');
            $table->json('detail');
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();

            $table->index(['severity', 'resolved_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('anomaly_events');
    }
};
