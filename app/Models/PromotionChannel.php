<?php

namespace App\Models;

use App\Promotion\RegistrableDomain;
use App\Pwa\PwaConfiguration;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

#[Fillable(['name', 'notes', 'promotion_host'])]
#[Hidden(['kwai_access_token'])]
class PromotionChannel extends Model
{
    use SoftDeletes;

    protected function casts(): array
    {
        return ['kwai_access_token' => 'encrypted'];
    }

    public function siteDomain(): BelongsTo
    {
        return $this->belongsTo(SiteDomain::class);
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

    public function savePromotionSettings(array $data): self
    {
        return DB::transaction(function () use ($data): self {
            $channel = $this->exists ? self::query()->lockForUpdate()->findOrFail($this->getKey()) : $this;
            $selection = $data['site_domain_id'] ?? null;
            if ($channel->site_domain_id === null && (! $channel->exists || filled($selection))) {
                $domain = SiteDomain::query()->where('purpose', SiteDomain::CHANNEL)
                    ->lockForUpdate()->find($selection);
                if ($domain === null || RegistrableDomain::fromHost($domain->host) !== $domain->host
                    || ! SiteDomain::query()->availableForPromotion($channel)->whereKey($domain->id)->exists()
                    || in_array($domain->host, SiteDomain::promotionRootsReservedBySubdomains($channel), true)) {
                    throw ValidationException::withMessages(['site_domain_id' => '请选择一个可用的渠道根域名。']);
                }
                $channel->siteDomain()->associate($domain);
                $channel->promotion_host = $domain->host;
            }

            $channel->fillPromotionSettings($data)->save();

            return $channel;
        }, 3);
    }

    public function promotionUrl(): string
    {
        $host = $this->promotion_host ?? app(PwaConfiguration::class)->read()['host'];
        $origin = $host === null ? rtrim(config('app.url'), '/') : 'https://'.$host;

        if ($this->site_domain_id !== null) {
            return $origin;
        }

        return $origin.route('promotion.visit', ['channel' => $this->code], absolute: false);
    }
}
