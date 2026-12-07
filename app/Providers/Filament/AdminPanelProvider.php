<?php

namespace App\Providers\Filament;

use App\Filament\Widgets\DashboardCalendarWidget;
use App\Filament\Widgets\DashboardDeadlinesGrid;
use App\Filament\Widgets\QuickActionsWidget;
use App\Filament\Widgets\SystemStatusWidget;
use App\Filament\Widgets\TopSystemStatusBarWidget;
use App\Filament\Widgets\TodayMiniBlockWidget;
use App\Filament\Widgets\DashboardModulesStatusWidget;
use App\Http\Middleware\EnsureLegalAccepted;
use App\Http\Middleware\SessionTimeout;
use App\Http\Middleware\EnsureApplicationAccess;
use App\Http\Middleware\EnsureSuperAdminEmail2FA;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\View\PanelsRenderHook;
use Illuminate\Contracts\View\View;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;

class AdminPanelProvider extends PanelProvider
{
    public function panel(
        Panel $panel
    ): Panel {
        return $panel
            ->default()
            ->id('admin')
            ->path('')
            ->login(
                \App\Filament\Pages\Auth\Login::class
            )
            ->passwordReset()
            ->profile(
                \App\Filament\Pages\Auth\EditProfile::class
            )
            ->colors([
                'primary' => Color::Amber,
            ])
            ->renderHook(
                PanelsRenderHook::GLOBAL_SEARCH_AFTER,
                fn (): View => view('filament.topbar.account-info'),
            )

            /*
            |--------------------------------------------------------------------------
            | Notification zvonce
            |--------------------------------------------------------------------------
            */

            ->databaseNotifications(
                isLazy: false,
            )
            ->databaseNotificationsPolling('60s')

            ->discoverResources(
                in: app_path(
                    'Filament/Resources'
                ),
                for:
                    'App\\Filament\\Resources'
            )
            ->discoverPages(
                in: app_path(
                    'Filament/Pages'
                ),
                for:
                    'App\\Filament\\Pages'
            )
            ->widgets([
                TopSystemStatusBarWidget::class,
                DashboardModulesStatusWidget::class,
                QuickActionsWidget::class,

                // SystemStatusWidget::class,
                // DashboardDeadlinesGrid::class,

                TodayMiniBlockWidget::class,
                DashboardCalendarWidget::class,
            ])
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                VerifyCsrfToken::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            ->authMiddleware([
                Authenticate::class,
                EnsureApplicationAccess::class,
                SessionTimeout::class,
                EnsureSuperAdminEmail2FA::class,
                EnsureLegalAccepted::class,
            ]);
    }
}