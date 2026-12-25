<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// 會員自助註冊信箱驗證欄位(防止攻擊者用他人 Email 搶註帳號)。
// 既有會員(多為後台管理員建立)回填 email_verified_at,維持完全向後相容。
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('members', function (Blueprint $table): void {
            $table->timestamp('email_verified_at')->nullable()->after('email');
            $table->string('email_verification_code_hash', 64)->nullable()->after('email_verified_at');
            $table->timestamp('email_verification_expires_at')->nullable()->after('email_verification_code_hash');
        });

        DB::statement('UPDATE members SET email_verified_at = COALESCE(created_at, NOW()) WHERE email_verified_at IS NULL');
    }

    public function down(): void
    {
        Schema::table('members', function (Blueprint $table): void {
            $table->dropColumn([
                'email_verified_at',
                'email_verification_code_hash',
                'email_verification_expires_at',
            ]);
        });
    }
};
