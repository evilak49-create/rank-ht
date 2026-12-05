<?php

namespace App\Models;

use App\Pwa\PwaConfiguration;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Arr;

#[Fillable(['name', 'notes', 'promotion_host'])]
#[Hidden(['kwai_access_token'])]
class PromotionChannel extends Model
{
    use SoftDeletes;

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

    public function fillPromotionSettings(array $data): self
    {
        $method = $data['promotion_method'] ?? null;
        $token = $data['kwai_access_token'] ?? null;

        return $this->fill(Arr::only($data, ['name', 'notes']))->forceFill([
            'kwai_pixel_id' => $method === 'kwai' ? $data['kwai_pixel_id'] : null,
            'kwai_access_token' => $method === 'kwai' ? (filled($token) ? $token : $this->kwai_access_token) : null,
            'meta_pixel_id' => $method === 'facebook' ? $data['meta_pixel_id'] : null,
        ]);
    }

    public function promotionUrl(): string
    {
        $host = $this->promotion_host ?? app(PwaConfiguration::class)->read()['host'];
        $origin = $host === null ? rtrim(config('app.url'), '/') : 'https://'.$host;

        return $origin.route('promotion.visit', ['channel' => $this->code], absolute: false);
    }
}
