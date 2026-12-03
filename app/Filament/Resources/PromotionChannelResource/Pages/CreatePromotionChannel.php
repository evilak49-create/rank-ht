<?php

namespace App\Filament\Resources\PromotionChannelResource\Pages;

use App\Filament\Resources\PromotionChannelResource;
use App\Models\PromotionChannel;
use App\Models\SiteDomain;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;

class CreatePromotionChannel extends CreateRecord
{
    protected static string $resource = PromotionChannelResource::class;

    protected static ?string $title = '新增渠道';

    protected function handleRecordCreation(array $data): Model
    {
        $host = SiteDomain::query()->where('purpose', SiteDomain::CHANNEL)->inRandomOrder()->value('host');
        if ($host === null) {
            throw ValidationException::withMessages(['data.name' => '请先在域名管理中添加用途为「渠道」的域名。']);
        }

        $channel = new PromotionChannel(Arr::only($data, ['name', 'notes']) + ['promotion_host' => $host]);
        $channel->forceFill(match ($data['promotion_method'] ?? null) {
            'kwai' => Arr::only($data, ['kwai_pixel_id', 'kwai_access_token']),
            'facebook' => Arr::only($data, ['meta_pixel_id']),
            default => [],
        })->save();

        return $channel;
    }
}
