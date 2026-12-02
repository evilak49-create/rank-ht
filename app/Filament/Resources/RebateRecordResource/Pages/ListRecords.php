<?php

namespace App\Filament\Resources\RebateRecordResource\Pages;

use App\Filament\Resources\RebateRecordResource;
use Filament\Resources\Pages\ListRecords as BaseListRecords;

class ListRecords extends BaseListRecords
{
    protected static string $resource = RebateRecordResource::class;

    public function hydrate(): void
    {
        abort_unless(RebateRecordResource::canViewAny(), 403);
    }
}
