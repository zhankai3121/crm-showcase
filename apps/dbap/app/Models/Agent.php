<?php

namespace App\Models;

use Database\Factories\AgentFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Spatie\Permission\Traits\HasRoles;

/**
 * 後台管理員 / 操作人員(staff)。table = `agents`(CONTRACTS §1)。
 *
 * 這三個屬性要手寫型別:欄位在資料庫是 text,真正的型別是 cast 之後的樣子,
 * 靜態分析看不出來(會以為 recovery codes 是字串)。
 *
 * @property string|null $totp_secret
 * @property Carbon|null $totp_confirmed_at
 * @property array<int, string>|null $totp_recovery_codes
 *                                                        RBAC 用 spatie/laravel-permission(HasRoles);前端經 session cookie 認證。
 */
class Agent extends Authenticatable
{
    /** @use HasFactory<AgentFactory> */
    use HasFactory, HasRoles, Notifiable;

    protected $fillable = ['name', 'email', 'password', 'must_change_credentials', 'status'];

    // totp_* 絕不出現在任何回應裡:secret 外洩等於 2FA 失效。
    protected $hidden = ['password', 'remember_token', 'totp_secret', 'totp_recovery_codes'];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'must_change_credentials' => 'boolean',
            // 以 APP_KEY 加密後入庫:資料庫備份 / 快照外洩時,拿到的不是可用的 TOTP 種子。
            'totp_secret' => 'encrypted',
            'totp_recovery_codes' => 'encrypted:array',
            'totp_confirmed_at' => 'datetime',
        ];
    }

    public function isActive(): bool
    {
        return $this->status === 'active';
    }

    /** 兩步驟驗證是否已啟用(有 secret 且已用一次正確驗證碼確認過)。 */
    public function hasTwoFactor(): bool
    {
        return $this->totp_secret !== null && $this->totp_confirmed_at !== null;
    }

    /** @return HasMany<AuditLog, $this> */
    public function auditLogs(): HasMany
    {
        return $this->hasMany(AuditLog::class, 'actor_id');
    }
}
