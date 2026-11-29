<?php

namespace App\Filament\Pages;

use App\Filament\Resources\RescuePacketResource;
use App\Models\User;
use App\Points\PointRules;
use App\Points\RescueFundSettings;
use Filament\Facades\Filament;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\DB;

class RescueFundConfiguration extends Page
{
    protected static ?string $title = '救援红包配置';

    protected static string|\UnitEnum|null $navigationGroup = '平台管理';

    public static function shouldRegisterNavigation(): bool
    {
        return ! RescuePacketResource::canViewAny();
    }

    protected static ?int $navigationSort = 15;

    protected string $view = 'filament.pages.rescue-fund-configuration';

    public array $data = [];

    public static function canAccess(): bool
    {
        $operator = Filament::auth()->user();

        return $operator instanceof User && $operator->hasPermission(RescueFundSettings::MANAGE);
    }

    public function mount(): void
    {
        abort_unless(self::canAccess(), 403);
        $current = DB::table('rescue_fund_settings')->where('id', 1)->firstOrFail();
        $this->form->fill([
            'enabled' => (bool) $current->packet_enabled,
            'loss_percent' => PointRules::display((int) $current->loss_percent_micros),
        ]);
    }

    public function hydrate(): void
    {
        abort_unless(self::canAccess(), 403);
    }

    public function form(Schema $schema): Schema
    {
        return $schema->statePath('data')->components([
            Toggle::make('enabled')->label('开放救援红包'),
            TextInput::make('loss_percent')->label('亏损比例')->inputMode('decimal')->suffix('%')
                ->rules(RescueFundSettings::PERCENT_RULES)->required()
                ->helperText('累计净亏损须达到本救援统计窗口充值的这个比例。'),
        ]);
    }

    public function save(): void
    {
        $operator = Filament::auth()->user();
        abort_unless($operator instanceof User && $operator->hasPermission(RescueFundSettings::MANAGE), 403);
        $data = $this->form->getState();
        DB::table('rescue_fund_settings')->where('id', 1)->update([
            'packet_enabled' => (bool) $data['enabled'],
            'loss_percent_micros' => PointRules::toUnits((string) $data['loss_percent']),
            'user_id' => $operator->id, 'updated_at' => now(),
        ]);

        Notification::make()->title('救援红包配置已保存')->success()->send();
    }
}
