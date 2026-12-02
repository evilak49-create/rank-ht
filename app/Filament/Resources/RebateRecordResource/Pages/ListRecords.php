<?php

namespace App\Filament\Resources\RebateRecordResource\Pages;

use App\Activities\BusinessClock;
use App\Filament\Resources\RebateRecordResource;
use Carbon\CarbonImmutable;
use Filament\Resources\Pages\ListRecords as BaseListRecords;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;

class ListRecords extends BaseListRecords
{
    protected static string $resource = RebateRecordResource::class;

    public const PRESETS = ['today' => '今天', 'yesterday' => '昨天', 'week' => '最近 7 天', 'month' => '最近 30 天'];

    public ?string $rangeFrom = null;

    public ?string $rangeUntil = null;

    #[Locked]
    public array $appliedSettlementRange = [];

    #[Locked]
    public ?string $settlementPreset = null;

    public function hydrate(): void
    {
        abort_unless(RebateRecordResource::canViewAny(), 403);
    }

    #[Computed]
    public function settlementTimezone(): string
    {
        return app(BusinessClock::class)->current(now());
    }

    public function useSettlementPreset(string $preset): void
    {
        abort_unless(isset(self::PRESETS[$preset]), 422);
        $today = CarbonImmutable::now($this->settlementTimezone)->startOfDay();
        [$from, $until] = match ($preset) {
            'today' => [$today, $today->endOfDay()],
            'yesterday' => [$today->subDay(), $today->subDay()->endOfDay()],
            'week' => [$today->subDays(6), $today->endOfDay()],
            'month' => [$today->subDays(29), $today->endOfDay()],
        };
        $this->rangeFrom = $from->format('Y-m-d\TH:i:s');
        $this->rangeUntil = $until->format('Y-m-d\TH:i:s');
        $this->applySettlementRange();
        $this->settlementPreset = $preset;
    }

    public function applySettlementRange(): void
    {
        $this->resetValidation();
        $rule = 'nullable|date_format:Y-m-d\TH:i,Y-m-d\TH:i:s';
        $this->validate(['rangeFrom' => $rule, 'rangeUntil' => $rule], [
            'rangeFrom.date_format' => '请输入有效的开始时间。', 'rangeUntil.date_format' => '请输入有效的结束时间。',
        ]);
        $from = $this->rangeFrom ? CarbonImmutable::parse($this->rangeFrom, $this->settlementTimezone)->utc() : null;
        $until = $this->rangeUntil ? CarbonImmutable::parse($this->rangeUntil, $this->settlementTimezone)->utc() : null;
        if ($from !== null && $until !== null && $from->gt($until)) {
            $this->addError('rangeUntil', '结束时间必须等于或晚于开始时间。');

            return;
        }

        $this->appliedSettlementRange = ['from' => $from?->toDateTimeString(), 'until' => $until?->toDateTimeString()];
        $this->settlementPreset = null;
        $this->resetPage();
    }

    public function clearSettlementRange(): void
    {
        $this->rangeFrom = $this->rangeUntil = null;
        $this->applySettlementRange();
    }
}
