<?php

namespace App\Providers\Filament;

use App\Filament\InitialsAvatarProvider;
use Filament\FontProviders\LocalFontProvider;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Pages\Dashboard;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\Widgets\AccountWidget;
use Filament\Widgets\FilamentInfoWidget;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Vite;
use Illuminate\View\Middleware\ShareErrorsFromSession;

class AdminPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('admin')
            ->path('admin')
            // No ->login(): the app already has one sign-in page. Filament
            // sends anyone unauthenticated to it, and User::canAccessPanel
            // decides who gets in from there.
            ->colors([
                'primary' => Color::hex('#2f5fd0'),  // --signal, see resources/css/tokens.css
                'danger' => Color::hex('#b3261e'),   // --alert
                'warning' => Color::hex('#8a5a00'),  // --flag
                'success' => Color::hex('#1d7a4e'),  // --ok
                'gray' => Color::hex('#66727a'),     // --slate-soft, the cool grey the ramp is built around
            ])
            // Filament's default font provider fetches from a font CDN and its
            // default avatar provider from ui-avatars.com. Both are render-time
            // dependencies on somebody else's uptime, and on a network that
            // does not allow them the panel loses its typeface and every
            // avatar. Point them at this app instead — resources/css/fonts.css
            // is built for exactly this, and the URL is resolved lazily because
            // the panel is constructed before there is always a manifest.
            ->font(
                'Geist Sans',
                url: fn (): string => Vite::asset('resources/css/fonts.css'),
                provider: LocalFontProvider::class,
            )
            ->defaultAvatarProvider(InitialsAvatarProvider::class)
            ->brandName(config('app.name'))
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\Filament\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\Filament\Pages')
            ->pages([
                Dashboard::class,
            ])
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\Filament\Widgets')
            ->widgets([
                AccountWidget::class,
                FilamentInfoWidget::class,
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
            ]);
    }
}
