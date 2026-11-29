<?php

namespace App\Filament\Resources\RescuePacketResource\Pages;

use App\Filament\Resources\RescueFundClaimResource;
use App\Filament\Resources\RescuePacketResource;
use Filament\Resources\Pages\ListRecords as BaseListRecords;

class ListRecords extends BaseListRecords
{
    protected static string $resource = RescuePacketResource::class;

    protected function getHeaderActions(): array
    {
        return [
            RescueFundClaimResource::configurationAction()->label('救援红包配置'),
        ];
    }
}
