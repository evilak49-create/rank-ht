<?php

namespace App\Filament\Resources;

use App\Filament\Resources\RescuePacketResource\Pages\ListRecords;
use App\Models\RescuePacket;
use App\Points\PointRules;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Carbon\Exceptions\InvalidFormatException;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Support\Enums\Width;
use Filament\Support\Facades\FilamentTimezone;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Table;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;

class RescuePacketResource extends Resource
{
    protected static ?string $model = RescuePacket::class;

    protected static ?string $pluralModelLabel = '救援红包';

    protected static string|\UnitEnum|null $navigationGroup = '平台管理';

    protected static ?int $navigationSort = 90;

    public static function canViewAny(): bool
    {
        return RescueFundClaimResource::canViewAny();
    }

    public static function table(Table $table): Table
    {
        return $table->modifyQueryUsing(fn (Builder $query) => $query->with(['member', 'quote']))
            ->defaultSort('id', 'desc')->columns([
                TextColumn::make('id')->label('红包编号')->sortable(),
                TextColumn::make('member.phone')->label('会员手机号')->searchable(),
                TextColumn::make('platform_name')->label('平台')->searchable(),
                TextColumn::make('business_day')->label('返利业务日')->sortable(),
                TextColumn::make('amount_cents')->label('金额')->formatStateUsing(fn (int $state) => self::money($state)),
                TextColumn::make('status')->label('状态')->state(fn (RescuePacket $record) => match (true) {
                    $record->opened_at !== null => '已拆',
                    $record->release_at === null || $record->release_at->isFuture() => '待派发',
                    default => '待拆',
                })->badge(),
                TextColumn::make('release_at')->label('派发时间')->dateTime()->sortable(),
                TextColumn::make('opened_at')->label('入账时间')->dateTime()->sortable(),
                TextColumn::make('recalculation')->label('返利复核')->state(fn (RescuePacket $record) => match (true) {
                    isset($record->calculation['manual_batch']) => '手工补发',
                    self::changed($record) => '结算有差异',
                    default => '一致',
                }),
            ])->filters([
                Filter::make('record')->label('红包编号')->schema([TextInput::make('id')->label('红包编号')->integer()])
                    ->query(fn (Builder $query, array $data) => $query->when(filled($data['id'] ?? null), fn (Builder $q) => $q->whereKey((int) $data['id']))),
                Filter::make('binding')->label('绑定编号')->schema([TextInput::make('id')->label('绑定编号')->integer()])
                    ->query(fn (Builder $query, array $data) => $query->when(filled($data['id'] ?? null),
                        fn (Builder $q) => $q->where('platform_binding_id', (int) $data['id']))),
            ])->recordActions([
                Action::make('calculation')->label('计算明细')->modalHeading('计算明细')
                    ->modalWidth(Width::TwoExtraLarge)->modalContent(self::details(...))
                    ->modalSubmitAction(false)->modalCancelActionLabel('关闭'),
                Action::make('ledger')->label('资金流水')
                    ->visible(fn (RescuePacket $record) => $record->opened_at && CashBalanceEntryResource::canViewAny())
                    ->url(fn (RescuePacket $record) => CashBalanceEntryResource::sourceUrl('rescue_packet', $record->id)),
            ]);
    }

    private static function changed(RescuePacket $record): bool
    {
        $quote = $record->quote;
        $saved = $record->calculation;

        return $quote === null || $quote->confirmed_at === null
            || $quote->rebate_cents !== ($saved['rebate_cents'] ?? null)
            || (int) $quote->point_rule_id !== (int) ($saved['rule_id'] ?? 0)
            || (int) ($quote->snapshot['deposit_cents'] ?? 0) !== ($saved['trigger_deposit_cents'] ?? null)
            || PointRules::toUnits($quote->snapshot['rebate_percent'] ?? '0') !== ($saved['actual_percent_micros'] ?? null)
            || PointRules::toUnits($quote->snapshot['max_rebate_percent'] ?? '0') !== ($saved['maximum_percent_micros'] ?? null);
    }

    private static function details(RescuePacket $record): View
    {
        $data = $record->calculation;
        $money = fn (string $key): ?string => isset($data[$key]) ? self::money($data[$key]) : null;
        $percent = fn (string $key): ?string => isset($data[$key])
            ? rtrim(rtrim(PointRules::display($data[$key]), '0'), '.').'%' : null;

        return view('filament.details.rescue-packet-calculation', [
            'amount' => self::money($record->amount_cents),
            'groups' => [
                '金额计算' => [
                    '本次返利充值' => $money('trigger_deposit_cents'),
                    '最高返利档' => $percent('maximum_percent_micros'),
                    '实际返利档' => $percent('actual_percent_micros'),
                ],
                '亏损核对' => [
                    '窗口充值' => $money('deposit_cents'),
                    '窗口净亏损' => $money('net_loss_cents'),
                    '要求亏损比例' => $percent('loss_percent_micros'),
                ],
                '快照与结算' => [
                    '期初快照' => self::snapshotTime($data['start']['observed_at'] ?? null),
                    '期末快照' => self::snapshotTime($data['end']['observed_at'] ?? null),
                    '结算编号' => $record->point_quote_id,
                ],
            ],
        ]);
    }

    private static function money(int|string $amount): string
    {
        return 'R$ '.BigDecimal::ofUnscaledValue($amount, 2);
    }

    private static function snapshotTime(?string $value): ?string
    {
        if (blank($value)) {
            return null;
        }

        try {
            return CarbonImmutable::parse($value)->setTimezone(FilamentTimezone::get())->format('Y-m-d H:i:s');
        } catch (InvalidFormatException) {
            return $value;
        }
    }

    public static function getPages(): array
    {
        return ['index' => ListRecords::route('/')];
    }
}
