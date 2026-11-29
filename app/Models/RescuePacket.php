<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'member_id', 'platform_id', 'platform_binding_id', 'platform_name', 'point_quote_id',
    'business_day', 'amount_cents', 'calculation', 'release_at', 'opened_at',
])]
class RescuePacket extends Model
{
    protected function casts(): array
    {
        return ['calculation' => 'array', 'amount_cents' => 'integer', 'release_at' => 'datetime', 'opened_at' => 'datetime'];
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }

    public function quote(): BelongsTo
    {
        return $this->belongsTo(PointQuote::class, 'point_quote_id');
    }
}
