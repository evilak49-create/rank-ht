<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\DB;

#[Fillable(['host', 'purpose'])]
class SiteDomain extends Model
{
    public const CHANNEL = 'channel';

    public const PWA = 'pwa';

    public const PURPOSES = [self::CHANNEL => '渠道', self::PWA => 'PWA'];

    public const MANAGE = 'system.manage-domains';

    public function promotionChannel(): HasOne
    {
        return $this->hasOne(PromotionChannel::class)->withTrashed();
    }

    #[Scope]
    protected function availableForPromotion(Builder $query, ?PromotionChannel $channel = null): void
    {
        $legacyChannels = PromotionChannel::query()->whereNull('site_domain_id')
            ->whereColumn('promotion_host', 'site_domains.host');
        if ($channel?->exists) {
            $legacyChannels->whereKeyNot($channel->getKey());
        }

        $query->where('purpose', self::CHANNEL)->whereDoesntHave('promotionChannel')->whereNotExists($legacyChannels);
    }

    public function whileUnbound(callable $change): mixed
    {
        return DB::transaction(function () use ($change): mixed {
            $domain = self::query()->lockForUpdate()->findOrFail($this->getKey());
            abort_if($domain->promotionChannel()->exists(), 409, '该域名已绑定渠道。');

            return $change($domain);
        }, 3);
    }
}
