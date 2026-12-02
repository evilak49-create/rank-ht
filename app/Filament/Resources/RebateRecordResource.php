<?php

namespace App\Filament\Resources;

use App\Filament\Resources\RebateRecordResource\Pages\ListRecords;
use App\Models\RebateRecord;
use Brick\Math\BigDecimal;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class RebateRecordResource extends Resource
{
    private const TYPES = ['rebate' => '现金返利', 'rescue_fund' => '救援金', 'rescue_packet' => '救援红包'];

    protected static ?string $model = RebateRecord::class;

    protected static ?string $pluralModelLabel = '返利记录';

    protected static string|\UnitEnum|null $navigationGroup = '资金管理';

    protected static ?int $navigationSort = 45;

    public static function canViewAny(): bool
    {
        return CashbackSettlementResource::canViewAny();
    }

    public static function getEloquentQuery(): Builder
    {
        return RebateRecord::history();
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('settled_at', 'desc')->emptyStateHeading('暂无返利或救援发放记录')->columns([
            TextColumn::make('id')->label('单号')->searchable(),
            TextColumn::make('member.phone')->label('会员账号')->searchable()->placeholder('—'),
            TextColumn::make('period_start')->label('结算起始时间')->state(fn (RebateRecord $record) => $record->periodTime(true))
                ->dateTime('Y-m-d H:i:s')->timezone(fn (ListRecords $livewire) => $livewire->settlementTimezone)->placeholder('—'),
            TextColumn::make('period_end')->label('结算结束时间')->state(fn (RebateRecord $record) => $record->periodTime(false))
                ->dateTime('Y-m-d H:i:s')->timezone(fn (ListRecords $livewire) => $livewire->settlementTimezone)->placeholder('—'),
            TextColumn::make('platform_name')->label('平台')->searchable()->placeholder('—'),
            TextColumn::make('period_deposit')->label('期间充值金额')
                ->formatStateUsing(self::money(...))->placeholder('—'),
            TextColumn::make('period_wager')->label('期间打码量')
                ->formatStateUsing(self::money(...))->placeholder('—'),
            TextColumn::make('period_loss')->label('本期亏损')
                ->formatStateUsing(self::money(...))->placeholder('—'),
            TextColumn::make('settlement_percent')->label('结算比例')->state(fn (RebateRecord $record) => $record->settlementPercent())->placeholder('—')
                ->tooltip(fn (RebateRecord $record): ?string => isset($record->calculation['trigger_deposit_cents'])
                    ? '红包金额按本次返利结算充值 '.self::money($record->calculation['trigger_deposit_cents']).' 乘以该比例计算。' : null),
            TextColumn::make('amount_cents')->label('结算金额')->formatStateUsing(self::money(...))->sortable(),
            TextColumn::make('source')->label('结算类型')->badge()->formatStateUsing(fn (string $state) => self::TYPES[$state]),
            TextColumn::make('settled_at')->label('结算时间')->dateTime('Y-m-d H:i:s')
                ->timezone(fn (ListRecords $livewire) => $livewire->settlementTimezone)->sortable(),
        ])->filters([
            SelectFilter::make('source')->label('结算类型')->options(self::TYPES),
        ])->modifyQueryUsing(fn (Builder $query, ListRecords $livewire) => $query
            ->when($livewire->appliedSettlementRange['from'] ?? null, fn (Builder $q, string $time) => $q->where('settled_at', '>=', $time))
            ->when($livewire->appliedSettlementRange['until'] ?? null, fn (Builder $q, string $time) => $q->where('settled_at', '<=', $time))
        )->header(fn (ListRecords $livewire) => view('filament.details.rebate-record-summary', [
            ...RebateRecord::summarize($livewire->getFilteredTableQuery()),
            'presets' => ListRecords::PRESETS,
            'activePreset' => $livewire->settlementPreset,
            'timezone' => $livewire->settlementTimezone,
        ]));
    }

    private static function money(int|string $state): string
    {
        return 'R$ '.BigDecimal::ofUnscaledValue($state, 2);
    }

    public static function getPages(): array
    {
        return ['index' => ListRecords::route('/')];
    }
}
