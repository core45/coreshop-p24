<?php

declare(strict_types=1);

namespace Core45\P24;

use Core45\P24\Filament\P24Plugin;
use Core45\Payments\Enums\PaymentMethodId;
use Core45\Payments\PaymentMethodRegistry;
use Filament\Panel;
use Illuminate\Support\ServiceProvider;

final class P24ServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/p24.php', 'p24');

        // register(), not boot(). Filament builds its panels during
        // FilamentServiceProvider::boot(), and Laravel runs every provider's register()
        // before any boot(), so registering the callback here is the only ordering that
        // is guaranteed to run before the panel's components are read.
        Panel::configureUsing(function (Panel $panel): void {
            if ($panel->getId() === config('payments-core.panel_id', 'admin')) {
                $panel->plugin(P24Plugin::make());
            }
        });
    }

    public function boot(): void
    {
        // extend() MUST run in boot(), not register().
        //
        // The registry singleton is bound by PaymentsCoreServiceProvider::register(),
        // and Laravel loads discovered providers in alphabetical order by class name:
        // Core45\P24 sorts before Core45\Payments. Resolving the registry from
        // register() would therefore build a throwaway instance that is later replaced
        // by the real singleton, and Przelewy24 would silently vanish from checkout —
        // no error, just a missing payment option.
        //
        // Laravel runs every provider's register() before any boot(), so by this point
        // the binding always exists, whatever the package is called.
        $this->app->make(PaymentMethodRegistry::class)->extend(PaymentMethodId::P24->value, P24PaymentMethod::class, [
            'active' => (bool) config('p24.active', false),
            'show_on_frontend' => (bool) config('p24.show_on_frontend', true),
            'pos' => false,
        ]);

        $this->publishes([
            __DIR__.'/../config/p24.php' => config_path('p24.php'),
        ], 'p24-config');

        // Loaded unconditionally, never behind config('p24.enabled') / route:cache
        // would then omit the webhook route on a flag flip, and payments would
        // initiate but never confirm. The METHOD is gated via the registry's
        // `active` flag above, not the route.
        $this->loadRoutesFrom(__DIR__.'/../routes/web.php');
    }
}
