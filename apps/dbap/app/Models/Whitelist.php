<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

// IP 白名單(綁 api_key)。CONTRACTS §1 whitelist。表名為單數 `whitelist`。
class Whitelist extends Model
{
    protected $table = 'whitelist';

    protected $fillable = ['api_key_id', 'ip_cidr'];

    /** @return BelongsTo<ApiKey, $this> */
    public function apiKey(): BelongsTo
    {
        return $this->belongsTo(ApiKey::class);
    }
}
