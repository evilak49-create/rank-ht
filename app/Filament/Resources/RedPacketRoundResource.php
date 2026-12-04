<?php

namespace App\Filament\Resources;

use App\Filament\Resources\RedPacketRoundResource\Pages\ListRedPacketRounds;
use App\Models\RedPacketRound;
use App\Models\RedPacketRule;
use App\Models\User;
use App\Points\PointRules;
use App\RedPackets\RedPackets;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Support\Enums\Width;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\Facades\DB;

class RedPacketRoundResource extends Resource
{
    protected static ?string $model = RedPacketRound::class;

    protected static ?string $pluralModelLabel = '红包管理';

    protected static string|\UnitEnum|null $navigationGroup = '活动管理';

    protected static ?int $navigationSort = 30;

    public static function canViewAny(): bool
    {
        return self::allowed('red-packets.view') || self::allowed('red-packets.manage');
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('id', 'desc')->columns([
            TextColumn::make('id')->label('红包编号')->sortable()->searchable(),
            TextColumn::make('member.phone')->label('会员手机号')->searchable(),
            TextColumn::make('invites_count')->label('已结算邀请')->counts('invites'),
            TextColumn::make('red_packet_rule_id')->label('规则版本'),
            TextColumn::make('threshold_cents')->label('提现门槛')->formatStateUsing(self::money(...)),
            TextColumn::make('initial_cents')->label('初始红包')->formatStateUsing(self::money(...)),
            TextColumn::make('balance_cents')->label('红包余额')->formatStateUsing(self::money(...)),
            TextColumn::make('frozen_cents')->label('冻结金额')->formatStateUsing(self::money(...)),
            TextColumn::make('created_at')->label('开启时间')->dateTime(),
            TextColumn::make('closed_at')->label('到账结清时间')->dateTime(),
        ])->recordActions([
            Action::make('cashflow')->label('红包流水')->modalSubmitAction(false)
                ->modalWidth(Width::ThreeExtraLarge)->modalCancelActionLabel('关闭')
                ->authorize(fn (): bool => self::canViewAny())
                ->modalContent(fn (RedPacketRound $record) => view('filament.red-packet-ledger', [
                    'entries' => DB::table('red_packet_entries')->where('red_packet_round_id', $record->id)->orderByDesc('id')->get(),
                ])),
            Action::make('invitations')->label('邀请明细')->visible(fn (): bool => RedPacketInviteResource::canViewAny())
                ->url(fn (RedPacketRound $record): string => RedPacketInviteResource::getUrl(parameters: [
                    'filters' => ['packet' => ['id' => (string) $record->id]],
                ])),
        ]);
    }

    public static function ratioAction(): Action
    {
        $labels = [
            'initial_min' => '初始比例最小值', 'initial_max' => '初始比例最大值',
            'invite_min' => '邀请比例最小值', 'invite_max' => '邀请比例最大值',
        ];

        return Action::make('configure_ratios')->label('设置红包比例')
            ->authorize(fn (): bool => self::allowed('red-packets.manage'))
            ->fillForm(fn (): array => array_map(fn (int $bps): string => PointRules::display($bps, 2),
                RedPacketRule::query()->latest('id')->firstOrFail()->ratios()))
            ->schema(array_map(fn (string $key, string $label) => TextInput::make($key)->label($label)
                ->inputMode('decimal')->suffix('%')->required(), array_keys($labels), $labels))
            ->action(fn (Action $action, array $data) => ActionForm::submit($action,
                fn () => app(RedPackets::class)->saveRatios($data, Filament::auth()->user())))
            ->successNotificationTitle('已保存红包比例');
    }

    public static function thresholdAction(): Action
    {
        return Action::make('configure_threshold')->label('设置提现门槛')
            ->authorize(fn () => self::allowed('red-packets.manage'))
            ->fillForm(fn () => ['threshold' => PointRules::display(RedPacketRule::query()->latest('id')->firstOrFail()->threshold_cents, 2)])
            ->schema([TextInput::make('threshold')->label('新轮次提现门槛（BRL）')->required()
                ->maxLength(9)->helperText('新门槛在下一轮开启时生效。')])
            ->action(fn (array $data) => app(RedPackets::class)->saveThreshold($data['threshold'], Filament::auth()->user()))
            ->successNotificationTitle('已保存提现门槛');
    }

    public static function dailyRangeAction(): Action
    {
        return Action::make('configure_daily_range')->label('设置每日免费红包')
            ->authorize(fn (): bool => self::allowed('red-packets.manage'))
            ->fillForm(function (): array {
                $rule = RedPacketRule::query()->latest('id')->firstOrFail();

                return ['minimum' => PointRules::display($rule->daily_min_cents, 2), 'maximum' => PointRules::display($rule->daily_max_cents, 2)];
            })
            ->schema([
                TextInput::make('minimum')->label('最低金额')->inputMode('decimal')->suffix('BRL')->required(),
                TextInput::make('maximum')->label('最高金额')->inputMode('decimal')->suffix('BRL')->required(),
            ])
            ->action(fn (Action $action, array $data) => ActionForm::submit($action,
                fn () => app(RedPackets::class)->saveDailyRange($data, Filament::auth()->user())))
            ->successNotificationTitle('已保存每日免费红包金额');
    }

    public static function getPages(): array
    {
        return ['index' => ListRedPacketRounds::route('/')];
    }

    public static function inviteRequirementsAction(): Action
    {
        return Action::make('configure_invite_requirements')->label('设置有效下级')
            ->authorize(fn (): bool => self::allowed('red-packets.manage'))
            ->fillForm(fn (): array => ['requirements' => RedPacketRule::query()->latest('id')->firstOrFail()->inviteRequirements()])
            ->schema([CheckboxList::make('requirements')->label('有效下级')->options(RedPacketRule::INVITE_REQUIREMENTS)
                ->required()->minItems(1)->helperText('须满足所有勾选条件。存款以绑定后实际入账为准。')])
            ->action(fn (Action $action, array $data) => ActionForm::submit($action,
                fn () => app(RedPackets::class)->saveInviteRequirements($data['requirements'], Filament::auth()->user())))
            ->successNotificationTitle('已保存有效下级条件');
    }

    public static function inviteMessageAction(): Action
    {
        return Action::make('configure_invite_message')->label('邀请文案')
            ->authorize(fn (): bool => self::allowed('red-packets.manage'))
            ->fillForm(fn (): array => ['message' => app(RedPackets::class)->pageCopy()['invite_message']])
            ->schema([Textarea::make('message')->label('邀请文案')->rows(4)->maxLength(500)
                ->helperText('复制或分享时会自动附上会员专属邀请链接。留空使用默认文案。')])
            ->action(fn (Action $action, array $data) => ActionForm::submit($action,
                fn () => app(RedPackets::class)->saveInviteMessage($data['message'] ?? null, Filament::auth()->user())))
            ->successNotificationTitle('邀请文案已更新');
    }

    public static function pageCopyAction(): Action
    {
        return Action::make('configure_page_copy')->label('设置红包活动文案')
            ->authorize(fn () => self::allowed('red-packets.manage'))
            ->fillForm(fn (): array => app(RedPackets::class)->pageCopy())
            ->schema([
                TextInput::make('opening_title')->label('活动标题')->required()->maxLength(80),
                Textarea::make('opening_description')->label('活动简介')->maxLength(240)->rows(2),
                TextInput::make('open_label')->label('拆红包按钮文案')->required()->maxLength(30),
                TextInput::make('balance_title')->label('累计红包标题')->required()->maxLength(80),
                TextInput::make('invite_label')->label('邀请按钮文案')->required()->maxLength(30),
                TextInput::make('rules_title')->label('活动规则标题')->required()->maxLength(80),
                RichEditor::make('rules_html')->label('活动规则')->required()->fileAttachments(false)
                    ->toolbarButtons([
                        ['h2', 'h3', 'bold', 'italic', 'underline'],
                        ['bulletList', 'orderedList', 'blockquote', 'link'],
                        ['undo', 'redo'],
                    ])->helperText('保存后会更新会员红包页面的文案。'),
            ])->action(fn (array $data) => app(RedPackets::class)->savePageCopy($data, Filament::auth()->user()))
            ->successNotificationTitle('红包活动文案已更新');
    }

    private static function money(int $state): string
    {
        return 'R$ '.PointRules::display($state, 2);
    }

    private static function allowed(string $permission): bool
    {
        $operator = Filament::auth()->user();

        return $operator instanceof User && $operator->hasPermission($permission);
    }
}
