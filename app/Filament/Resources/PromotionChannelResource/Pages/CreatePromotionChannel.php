<?php

namespace App\Filament\Resources\PromotionChannelResource\Pages;

use App\Filament\Resources\PromotionChannelResource;
use App\Models\PromotionChannel;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class CreatePromotionChannel extends CreateRecord
{
    protected static string $resource = PromotionChannelResource::class;

    protected static ?string $title = '新增渠道';

    protected function handleRecordCreation(array $data): Model
    {
        try {
            return (new PromotionChannel)->savePromotionSettings($data);
        } catch (ValidationException $exception) {
            throw ValidationException::withMessages(['data.site_domain_id' => $exception->errors()['site_domain_id']]);
        }
    }
}
