<?php

namespace App\Models;

use App\Pwa\PwaConfiguration;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['name', 'notes', 'promotion_host'])]
#[Hidden(['kwai_access_token'])]
class PromotionChannel extends Model
{
    protected function casts(): array
    {
        return ['kwai_access_token' => 'encrypted'];
    }

    protected static function booted(): void
    {
        static::creating(function (self $channel): void {
            $channel->code = bin2hex(random_bytes(16));
        });
    }

    public function promotionUrl(): string
    {
        $host = $this->promotion_host ?? app(PwaConfiguration::class)->read()['host'];
        $origin = $host === null ? rtrim(config('app.url'), '/') : 'https://'.$host;

        return $origin.route('promotion.visit', ['channel' => $this->code], absolute: false);
    }
}
