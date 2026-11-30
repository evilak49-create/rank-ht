<?php

namespace App\Filament\Resources;

use App\Filament\Resources\PixWithdrawalResource\Pages\ListPixWithdrawals;
use App\Models\PixWithdrawal;
use App\Models\User;
use App\Points\PointRules;
use App\RedPackets\Cpf;
use App\RedPackets\PixWithdrawals;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Facades\Filament;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Support\Enums\Width;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PixWithdrawalResource extends Resource
{
    protected static ?string $model = PixWithdrawal::class;

    protected static ?string $pluralModelLabel = '提现管理';

    protected static string|\UnitEnum|null $navigationGroup = '资金管理';

    protected static ?int $navigationSort = 10;

    public const STATUSES = [
        'pending' => '待审核', 'processing' => '出款处理中', 'unresolved' => '结果待确认',
        'paid' => '已到账', 'failed' => '出款失败', 'rejected' => '已拒绝',
        'cancelled' => '已取消',
    ];

    private const EVENTS = [
        'submitted' => '提交提现', 'approved' => '审核通过', 'rejected' => '审核驳回并解冻',
        'rejected_deducted' => '审核拒绝并扣款', 'cancelled' => '取消提现并退回款项',
        'resumed' => '恢复出款', 'paused' => '暂停出款', 'lookup_requested' => '人工申请查单',
        'send_started' => '领取出款任务', 'lookup_started' => '开始查单', 'paid' => '确认到账',
        'failed' => '确认失败并解冻', 'result_unknown' => '渠道结果待确认', 'needs_review' => '转人工核对',
        'cpf_viewed' => '查看 CPF', 'awaiting_callback' => '等待三方回调', 'callback_pending' => '收到三方处理中回调',
        'manual_approved' => '审核通过，待人工出款', 'paid_manually' => '已登记人工出款',
        'u2cpay_attempt_cancelled' => 'U2Cpay 确认原单不存在，取消本次出款并退回待审核',
    ];

    public static function canViewAny(): bool
    {
        return self::allowed('pix.view');
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with(['member', 'reviewer', 'task']);
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('created_at', 'asc')->columns([
            TextColumn::make('order_number')->label('订单号')->searchable(),
            TextColumn::make('member.phone')->label('会员手机号')->searchable(),
            TextColumn::make('funding_source')->label('提现来源')
                ->state(fn (PixWithdrawal $record): string => $record->red_packet_round_id === null ? '可用余额' : '红包'),
            TextColumn::make('recipient_name_snapshot')->label('申请时真实姓名')->placeholder('—')
                ->visible(fn (): bool => self::allowed('pix.review'))->copyable(),
            TextColumn::make('cpf_snapshot')->label('申请时 CPF')
                ->state(fn (PixWithdrawal $record): ?string => self::allowed('pix.review') ? $record->cpf_snapshot : Cpf::mask($record->cpf_snapshot))
                ->copyable(fn (): bool => self::allowed('pix.review')),
            TextColumn::make('amount_cents')->label('提现金额')->formatStateUsing(fn (int $state) => 'R$ '.PointRules::display($state, 2)),
            TextColumn::make('status')->label('状态')->badge()
                ->color(FundOrderStatusColor::for(...))
                ->formatStateUsing(fn (string $state) => self::STATUSES[$state]),
            TextColumn::make('payout_channel_name')->label('出款渠道')->placeholder('—'),
            TextColumn::make('payout_number')->label('出款单号')->placeholder('—')->copyable()
                ->url(fn (PixWithdrawal $record): ?string => $record->payout_number === null ? null
                    : PixPayoutResource::getUrl('index', ['search' => $record->order_number])),
            TextColumn::make('reviewer.username')->label('审核员')->toggleable(),
            TextColumn::make('hold')->label('处理提示')->state(fn (PixWithdrawal $record): ?string => match (true) {
                $record->task?->needs_review_at !== null && $record->status === 'unresolved' => '待人工核对',
                $record->task?->paused_at !== null => '已暂停出款',
                self::awaitingManualTransfer($record) => '待人工出款',
                $record->status === 'pending' && $record->member->disabled_at !== null => '会员禁用，暂停审核',
                default => null,
            }),
            TextColumn::make('channel_reference')->label('渠道流水号')->toggleable(),
            TextColumn::make('review_reason')->label('拒绝理由')->toggleable(),
            TextColumn::make('created_at')->label('申请时间')->dateTime()->sortable(),
            TextColumn::make('wait_minutes')->label('等待时长')->state(fn (PixWithdrawal $record): ?string => $record->status === 'pending'
                ? $record->created_at?->diffForHumans(['parts' => 2]) : null)->placeholder('—'),
            TextColumn::make('paid_at')->label('到账时间')->dateTime()->sortable(),
        ])->filters([
            SelectFilter::make('status')->label('状态')->options(self::STATUSES),
            SelectFilter::make('funding_source')->label('提现来源')->options(['cash' => '可用余额', 'red_packet' => '红包'])
                ->query(fn (Builder $query, array $data): Builder => match ($data['value'] ?? null) {
                    'cash' => $query->whereNull('red_packet_round_id'),
                    'red_packet' => $query->whereNotNull('red_packet_round_id'),
                    default => $query,
                }),
        ])
            ->recordActions([
                ActionGroup::make([
                    Action::make('approve')->label('审核通过并出款')
                        ->authorize(fn () => self::allowed('pix.review'))->visible(self::mayReview(...))
                        ->modalSubmitActionLabel('确认出款')
                        ->modalDescription('选定三方渠道并确认后发起出款，出款结果由三方回调确认。')
                        ->schema([
                            Select::make('channel')->label('出款渠道')->required()->searchable()->live()
                                ->options(fn (PixWithdrawal $record): array => app(PixWithdrawals::class)->payoutOptions($record))
                                ->afterStateUpdated(function (PixWithdrawal $record, Set $set, ?string $state): void {
                                    $balance = $state === null ? null : app(PixWithdrawals::class)->previewBalance($record, self::operator(), $state);
                                    $set('preview_balance_cents', $balance);
                                }),
                            Hidden::make('preview_balance_cents'),
                            Placeholder::make('channel_balance')->label('三方可用余额')
                                ->visible(fn (Get $get): bool => filled($get('channel')))
                                ->content(function (Get $get, PixWithdrawal $record): string {
                                    $balance = $get('preview_balance_cents');
                                    if ($balance === null) {
                                        return '余额查询失败，可以继续出款。';
                                    }

                                    $money = ($balance < 0 ? '−' : '').'R$ '.PointRules::display(abs((int) $balance), 2);

                                    return (int) $balance < $record->amount_cents ? $money.' · 三方可用余额不足' : $money;
                                }),
                            TextInput::make('recipient_name')->label('CPF 持有人真实姓名')->maxLength(120)
                                ->visible(fn (Get $get, PixWithdrawal $record): bool => filled($get('channel')) && blank($record->recipient_name_snapshot))
                                ->required(fn (Get $get, PixWithdrawal $record): bool => filled($get('channel')) && blank($record->recipient_name_snapshot)),
                        ])->action(fn (Action $action, PixWithdrawal $record, array $data) => ActionForm::submit($action, function () use ($record, $data): void {
                            if (isset($data['preview_balance_cents']) && (int) $data['preview_balance_cents'] < $record->amount_cents) {
                                throw ValidationException::withMessages(['channel' => '三方可用余额不足']);
                            }

                            app(PixWithdrawals::class)->approveCallbackPayout($record, self::operator(), $data['channel'], $data['recipient_name'] ?? null);
                        })),
                    Action::make('reject')->label('拒绝并扣款')->color('danger')
                        ->authorize(fn () => self::allowed('pix.review'))
                        ->visible(fn (PixWithdrawal $record): bool => $record->member->disabled_at === null && $record->canCloseWithoutPayout($record->task))
                        ->modalDescription(fn (PixWithdrawal $record): string => self::awaitingManualTransfer($record)
                            ? '请先核实渠道尚未转账。拒绝后将扣除这笔冻结款。' : '拒绝后将扣除这笔冻结款。')
                        ->schema([Textarea::make('reason')->label('拒绝理由')->maxLength(300)->required()])
                        ->action(fn (Action $action, PixWithdrawal $record, array $data) => ActionForm::submit($action,
                            fn () => app(PixWithdrawals::class)->reject($record, self::operator(), $data['reason']))),
                    Action::make('cancel')->label('取消并退回')->requiresConfirmation()
                        ->modalHeading('取消提现订单')->modalSubmitActionLabel('确认取消')->modalCancelActionLabel('返回')
                        ->authorize(fn () => self::allowed('pix.review'))
                        ->visible(fn (PixWithdrawal $record): bool => $record->canCloseWithoutPayout($record->task))
                        ->modalDescription(fn (PixWithdrawal $record): string => self::awaitingManualTransfer($record)
                            ? '请先核实渠道尚未转账。取消后将冻结款退回原来源。' : '取消后将冻结款退回原来源。')
                        ->action(fn (PixWithdrawal $record) => app(PixWithdrawals::class)->cancel($record, self::operator())),
                    self::cancelUnacceptedPayoutAction(),
                    Action::make('manual_paid')->label('登记人工出款')->authorize(fn () => self::allowed('pix.review'))
                        ->visible(self::awaitingManualTransfer(...))
                        ->modalDescription(fn (PixWithdrawal $record): string => '请确认已通过'.($record->payout_channel_name ?? '人工 Pix 转账').'完成出款，再登记实际流水号。')
                        ->schema([
                            TextInput::make('reference')->label('Pix 转账流水号')->maxLength(190)->required()
                                ->rule('regex:/\A[A-Za-z0-9._-]+\z/'),
                        ])->action(fn (PixWithdrawal $record, array $data) => app(PixWithdrawals::class)->confirmManualTransfer($record, self::operator(), $data['reference'])),
                    Action::make('resume')->label('恢复出款')->requiresConfirmation()
                        ->authorize(fn () => self::allowed('pix.resume'))
                        ->visible(fn (PixWithdrawal $record): bool => $record->payout_number === null && $record->status === 'processing'
                            && $record->task?->paused_at !== null && $record->member->disabled_at === null)
                        ->action(fn (PixWithdrawal $record) => app(PixWithdrawals::class)->resume($record, self::operator())),
                    Action::make('lookup')->label('申请查单')->requiresConfirmation()
                        ->authorize(fn () => self::allowed('pix.review'))
                        ->visible(fn (PixWithdrawal $record): bool => $record->canRequestLookup($record->task))
                        ->action(fn (PixWithdrawal $record) => app(PixWithdrawals::class)->requestLookup($record, self::operator())),
                ])->label('审核订单')->button()->color('gray'),
                Action::make('view_payout')->label('出款单')
                    ->url(fn (PixWithdrawal $record): string => PixPayoutResource::getUrl('index', ['search' => $record->order_number]))
                    ->visible(fn (PixWithdrawal $record): bool => $record->payout_number !== null || $record->payout_channel_name !== null || $record->task !== null),
                Action::make('packet_history')->label('红包记录')
                    ->url(fn (PixWithdrawal $record): string => RedPacketRoundResource::getUrl('index', ['search' => (string) $record->red_packet_round_id]))
                    ->visible(fn (PixWithdrawal $record): bool => $record->red_packet_round_id !== null && RedPacketRoundResource::canViewAny()),
                Action::make('cash_history')->label('现金流水')
                    ->url(fn (PixWithdrawal $record): string => CashBalanceEntryResource::orderUrl('withdrawal', $record->id))
                    ->visible(fn (PixWithdrawal $record): bool => $record->red_packet_round_id === null && CashBalanceEntryResource::canViewAny()),
                self::historyAction(),
            ]);
    }

    public static function cancelUnacceptedPayoutAction(): Action
    {
        return Action::make('cancel_unaccepted_payout')->label('取消出款并重新审核')->requiresConfirmation()
            ->authorize(fn () => self::allowed('pix.review'))
            ->visible(fn (PixWithdrawal $record): bool => $record->canCancelUnacceptedU2cPayout($record->task))
            ->modalDescription('系统将向 U2Cpay 查单。渠道确认原单不存在后，款项继续冻结，可在 Pix 提现列表重新审核。')
            ->modalSubmitActionLabel('查单并取消')
            ->action(function (Action $action, PixWithdrawal $record): void {
                try {
                    app(PixWithdrawals::class)->cancelUnacceptedU2cPayout($record, self::operator());
                } catch (ValidationException $exception) {
                    Notification::make()->title($exception->getMessage())->warning()->send();
                    $action->halt();
                }

                Notification::make()->title('本次出款已取消，提现已退回待审核')->success()->send();
            });
    }

    public static function historyAction(): Action
    {
        return Action::make('history')->label('处理记录')->authorize(fn () => self::canViewAny())
            ->modalWidth(Width::TwoExtraLarge)
            ->modalContent(fn (PixWithdrawal $record) => view('filament.details.event-history', ['events' => DB::table('pix_events')
                ->leftJoin('users', 'users.id', '=', 'pix_events.user_id')
                ->where('pix_withdrawal_id', $record->id)->orderByDesc('pix_events.id')
                ->limit(20)->get(['event', 'pix_events.payout_number', 'pix_events.created_at', 'users.username'])
                ->map(fn ($event): array => [
                    'title' => self::EVENTS[$event->event] ?? $event->event,
                    'time' => $event->created_at,
                    'operator' => $event->username,
                    'reference' => $event->payout_number,
                    'reason' => in_array($event->event, ['rejected', 'rejected_deducted'], true) ? $record->review_reason : null,
                ])]))
            ->modalSubmitAction(false)->modalCancelActionLabel('关闭');
    }

    public static function getPages(): array
    {
        return ['index' => ListPixWithdrawals::route('/')];
    }

    private static function mayReview(PixWithdrawal $record): bool
    {
        return $record->status === 'pending' && $record->member->disabled_at === null;
    }

    private static function awaitingManualTransfer(PixWithdrawal $record): bool
    {
        return $record->status === 'processing' && $record->usesManualPayout($record->task);
    }

    private static function allowed(string $permission): bool
    {
        $operator = Filament::auth()->user();

        return $operator instanceof User && $operator->hasPermission($permission);
    }

    private static function operator(): User
    {
        $operator = Filament::auth()->user();
        abort_unless($operator instanceof User, 403);

        return $operator;
    }
}
