<?php

namespace App\Providers;

use App\Auth\AdminUserProvider;
use App\Events\AppNotificationCreated;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\DevCommands;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureDefaults();
        $this->registerUserProviders();

        DevCommands::artisan(
            'queue:listen --queue='.AppNotificationCreated::QUEUE.',default --tries=1 --timeout=0',
            'queue',
        );
    }

    /**
     * Register custom authentication providers.
     */
    protected function registerUserProviders(): void
    {
        Auth::provider('admin-eloquent', function ($app, array $config) {
            return new AdminUserProvider($app['hash'], $config['model']);
        });
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        Password::defaults(fn (): ?Password => app()->isProduction()
            ? Password::min(12)
                ->mixedCase()
                ->letters()
                ->numbers()
                ->symbols()
                ->uncompromised()
            : null,
        );
    }
}
