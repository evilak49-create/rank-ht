<?php

namespace App\Filament\Resources;

use App\Filament\Resources\RescuePacketResource\Pages\ListRecords;
use App\Models\RescuePacket;
use App\Points\PointRules;
use Brick\Math\BigDecimal;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\HtmlString;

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
                TextColumn::make('recalculation')->label('返利复核')->state(fn (RescuePacket $record) => self::changed($record) ? '结算有差异' : '一致'),
            ])->filters([
                Filter::make('record')->label('红包编号')->schema([TextInput::make('id')->label('红包编号')->integer()])
                    ->query(fn (Builder $query, array $data) => $query->when(filled($data['id'] ?? null), fn (Builder $q) => $q->whereKey((int) $data['id']))),
                Filter::make('binding')->label('绑定编号')->schema([TextInput::make('id')->label('绑定编号')->integer()])
                    ->query(fn (Builder $query, array $data) => $query->when(filled($data['id'] ?? null),
                        fn (Builder $q) => $q->where('platform_binding_id', (int) $data['id']))),
            ])->recordActions([
                Action::make('calculation')->label('计算明细')->modalHeading('计算明细')
                    ->modalContent(fn (RescuePacket $record) => self::details($record))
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

    private static function details(RescuePacket $record): HtmlString
    {
        $data = $record->calculation;
        $rows = [
            '期初快照' => $data['start']['observed_at'] ?? '—',
            '期末快照' => $data['end']['observed_at'] ?? '—',
            '窗口充值' => self::money($data['deposit_cents'] ?? 0),
            '窗口净亏损' => self::money($data['net_loss_cents'] ?? 0),
            '亏损比例' => PointRules::display($data['loss_percent_micros'] ?? 0).'%',
            '本次返利充值' => self::money($data['trigger_deposit_cents'] ?? 0),
            '实际返利档' => PointRules::display($data['actual_percent_micros'] ?? 0).'%',
            '最高返利档' => PointRules::display($data['maximum_percent_micros'] ?? 0).'%',
            '结算编号' => $record->point_quote_id,
        ];

        return new HtmlString('<dl>'.collect($rows)->map(fn ($value, $label) => '<dt>'.e($label).'</dt><dd>'.e($value).'</dd>')->implode('').'</dl>');
    }

    private static function money(int|string $amount): string
    {
        return 'R$ '.BigDecimal::ofUnscaledValue($amount, 2);
    }

    public static function getPages(): array
    {
        return ['index' => ListRecords::route('/')];
    }
}
