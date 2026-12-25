<?php

namespace App\Models;

use Database\Factories\MemberFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;

// 會員 / 客戶(CRM)。CONTRACTS §1 members。
// 會員自助前端(front-member)經 session cookie 認證(guard `member`),帳號 = email。
/**
 * 屬性型別手寫在這裡:欄位的真實型別是 cast 之後的樣子(datetime → Carbon、
 * decimal → string),靜態分析從 schema 看不出來。
 *
 * @property int $id
 * @property string $name
 * @property string $email
 * @property Carbon|null $email_verified_at
 * @property string|null $email_verification_code_hash
 * @property Carbon|null $email_verification_expires_at
 * @property string|null $password
 * @property string $status
 * @property string|null $company
 * @property string|null $tax_id
 * @property string $invoice_type
 * @property string $carrier_type
 * @property string|null $carrier_code
 */
class Member extends Authenticatable
{
    /** @use HasFactory<MemberFactory> */
    use HasFactory, Notifiable;

    protected $fillable = [
        'name', 'email', 'email_verified_at', 'email_verification_code_hash', 'email_verification_expires_at',
        'password', 'must_change_password', 'company', 'status',
        'tax_id', 'invoice_type', 'carrier_type', 'carrier_code', 'tags', 'notes',
    ];

    protected $hidden = ['password', 'remember_token', 'email_verification_code_hash'];

    protected function casts(): array
    {
        return [
            'tags' => 'array',
            'password' => 'hashed',
            'must_change_password' => 'boolean',
            'email_verified_at' => 'datetime',
            'email_verification_expires_at' => 'datetime',
        ];
    }

    /**
     * 會員處於這些狀態時,手上的 API 金鑰一律視為停權(權益快照回 suspended)。
     * 刻意不含 `lead`:它是 members.status 的 DB 預設值,後台新增客戶時沒有狀態欄位,
     * 大多數有訂閱的客戶實際上就停在 lead——把它算進去等於一上線就切斷所有人的金鑰。
     *
     * @var list<string>
     */
    public const API_BLOCKED_STATUSES = ['suspended', 'churned'];

    public function isActive(): bool
    {
        return $this->status === 'active';
    }

    public function isEmailVerified(): bool
    {
        return $this->email_verified_at !== null;
    }

    /** 此會員的 API 金鑰是否該被擋(停權 / 流失)。 */
    public function blocksApiAccess(): bool
    {
        return in_array($this->status, self::API_BLOCKED_STATUSES, true);
    }

    /** @return HasMany<Subscription, $this> */
    public function subscriptions(): HasMany
    {
        return $this->hasMany(Subscription::class);
    }

    /** @return HasMany<ApiKey, $this> */
    public function apiKeys(): HasMany
    {
        return $this->hasMany(ApiKey::class);
    }

    /** @return HasMany<MemberActivity, $this> */
    public function activities(): HasMany
    {
        return $this->hasMany(MemberActivity::class);
    }
}
