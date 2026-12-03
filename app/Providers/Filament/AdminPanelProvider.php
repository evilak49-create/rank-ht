<?php

namespace App\Providers\Filament;

use App\Activities\BusinessClock;
use App\Auth\AdminAppAuthentication;
use App\Filament\Pages\AdminLogin;
use App\Filament\Pages\AiSettings;
use App\Filament\Pages\Dashboard;
use App\Filament\Pages\MemberVerificationSettings;
use App\Filament\Pages\OssSettings;
use App\Filament\Pages\PwaSettingsPage;
use App\Filament\Pages\RebateConfiguration;
use App\Filament\Pages\RescueFundConfiguration;
use App\Filament\Pages\SupportSettings;
use App\Filament\Resources\AdminAccessAuditResource;
use App\Filament\Resources\AdminAccountResource;
use App\Filament\Resources\AdminRoleResource;
use App\Filament\Resources\AnnouncementResource;
use App\Filament\Resources\BusinessTimezoneResource;
use App\Filament\Resources\CashBalanceEntryResource;
use App\Filament\Resources\PlatformBindingAttemptResource;
use App\Filament\Resources\PixPayoutChannelResource;
use App\Filament\Resources\PixPayoutResource;
use App\Filament\Resources\RescueFundClaimResource;
use App\Filament\Resources\RescuePacketResource;
use App\Filament\Resources\CashbackSettlementResource;
use App\Filament\Resources\HelpArticleResource;
use App\Filament\Resources\MemberCheckinResource;
use App\Filament\Resources\MemberResource;
use App\Filament\Resources\PromotionChannelResource;
use App\Filament\Resources\PixWithdrawalResource;
use App\Filament\Resources\PlatformFundOrderResource;
use App\Filament\Resources\PlatformResource;
use App\Filament\Resources\PlatformReviewBatchResource;
use App\Filament\Resources\PlatformReviewResource;
use App\Filament\Resources\ProtectionClaimResource;
use App\Filament\Resources\ProtectionTermResource;
use App\Filament\Resources\RebateRecordResource;
use App\Filament\Resources\RedPacketInviteResource;
use App\Filament\Resources\RedPacketRoundResource;
use App\Filament\Resources\SiteBannerResource;
use App\Filament\Resources\SiteDomainResource;
use App\Filament\Resources\SupportConversationResource;
use App\Filament\Resources\SupportFaqResource;
use App\Filament\Widgets\OperationsOverview;
use App\Filament\Widgets\OperationsQueue;
use App\Http\Middleware\RequireAdminIp;
use App\Http\Middleware\RequireAdminTotp;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Navigation\NavigationGroup;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Schemas\Schema;
use Filament\Support\Facades\FilamentTimezone;
use Filament\Tables\Table;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;

class AdminPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('admin')
            ->path('admin')
            ->bootUsing(function (): void {
                FilamentTimezone::set(fn (): string => once(fn (): string => app(BusinessClock::class)->current(now())));
                Table::configureUsing(fn (Table $table) => $table->defaultDateTimeDisplayFormat('Y-m-d H:i:s'));
                Schema::configureUsing(fn (Schema $schema) => $schema->defaultDateTimeDisplayFormat('Y-m-d H:i:s'));
            })
            ->login(AdminLogin::class)
            ->authGuard('web')
            ->multiFactorAuthentication(AdminAppAuthentication::make()->brandName('返利网运营后台')->codeWindow(1), isRequired: true)
            ->multiFactorAuthenticationRequiredMiddlewareName(RequireAdminTotp::class)
            ->persistentMiddleware([RequireAdminTotp::class])
            ->brandName('返利网运营后台')
            ->navigationGroups([
                NavigationGroup::make('会员管理'),
                NavigationGroup::make('推广管理'),
                NavigationGroup::make('平台管理'),
                NavigationGroup::make('域名管理'),
                NavigationGroup::make('资金管理'),
                NavigationGroup::make('活动管理'),
                NavigationGroup::make('内容管理'),
                NavigationGroup::make('客服管理'),
                NavigationGroup::make('系统管理'),
            ])
            ->pages([Dashboard::class, OssSettings::class, PwaSettingsPage::class, AiSettings::class, SupportSettings::class, MemberVerificationSettings::class, RebateConfiguration::class, RescueFundConfiguration::class])
            ->widgets([OperationsOverview::class, OperationsQueue::class])
            ->resources([
                MemberResource::class, PromotionChannelResource::class, PlatformResource::class, PlatformReviewResource::class, PlatformReviewBatchResource::class,
                SiteDomainResource::class,
                CashBalanceEntryResource::class, PixPayoutResource::class, PixPayoutChannelResource::class,
                RebateRecordResource::class,
                MemberCheckinResource::class, BusinessTimezoneResource::class, PlatformFundOrderResource::class,
                SiteBannerResource::class, AnnouncementResource::class, HelpArticleResource::class,
                RedPacketRoundResource::class, RedPacketInviteResource::class, PixWithdrawalResource::class,
                ProtectionTermResource::class, ProtectionClaimResource::class, CashbackSettlementResource::class, RescueFundClaimResource::class, RescuePacketResource::class,
                PlatformBindingAttemptResource::class,
                AdminAccountResource::class, AdminRoleResource::class, AdminAccessAuditResource::class,
                SupportConversationResource::class, SupportFaqResource::class,
            ])
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                RequireAdminIp::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                PreventRequestForgery::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            ->authMiddleware([Authenticate::class], isPersistent: true);
    }
}
