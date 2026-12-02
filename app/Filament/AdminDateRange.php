<?php

namespace App\Filament;

use Carbon\CarbonImmutable;
use Carbon\Exceptions\InvalidFormatException;
use Filament\Support\Facades\FilamentTimezone;
use Illuminate\Database\Eloquent\Builder;

class AdminDateRange
{
    public static function apply(Builder $query, array $data, string $column): Builder
    {
        $from = self::day($data['from'] ?? null);
        $until = self::day($data['until'] ?? null);

        return $query->when($from, fn (Builder $q) => $q->where($column, '>=', $from->utc()))
            ->when($until, fn (Builder $q) => $q->where($column, '<', $until->addDay()->startOfDay()->utc()));
    }

    private static function day(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || ! preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/', $value)) {
            return null;
        }

        try {
            $date = CarbonImmutable::createFromFormat('!Y-m-d', $value, FilamentTimezone::get());

            return $date?->format('Y-m-d') === $value ? $date : null;
        } catch (InvalidFormatException) {
            return null;
        }
    }
}
