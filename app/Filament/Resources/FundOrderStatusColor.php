<?php

namespace App\Filament\Resources;

use Filament\Support\Colors\Color;

class FundOrderStatusColor
{
    public static function for(string $state): string|array
    {
        return match ($state) {
            'pending' => 'warning',
            'processing' => 'info',
            'unresolved' => Color::Violet,
            'paid' => 'success',
            'failed' => 'danger',
            'rejected' => Color::Pink,
            default => 'gray',
        };
    }
}
