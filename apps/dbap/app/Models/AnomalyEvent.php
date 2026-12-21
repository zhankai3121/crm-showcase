<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

// 異常事件。CONTRACTS §1 anomaly_events。
class AnomalyEvent extends Model
{
    protected $fillable = ['api_key_id', 'type', 'severity', 'detail', 'resolved_at'];

    protected function casts(): array
    {
        return [
            'detail' => 'array',
            'resolved_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<ApiKey, $this> */
    public function apiKey(): BelongsTo
    {
        return $this->belongsTo(ApiKey::class);
    }
}
