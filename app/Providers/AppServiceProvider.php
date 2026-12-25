<?php

namespace App\Providers;

use App\Auth\AdminUserProvider;
use App\Events\AppNotificationCreated;
use Carbon\CarbonImmutable;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\DevCommands;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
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
        $this->configureApiRateLimiting();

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
     * Configure rate limiting for the sensitive API endpoints.
     *
     * Limits per IP stay generous because mobile users often share one address.
     */
    protected function configureApiRateLimiting(): void
    {
        RateLimiter::for('api-login', fn (Request $request): array => [
            $this->apiLimit(5, 'account:'.$this->emailKey($request).'|'.$request->ip()),
            $this->apiLimit(20, 'email:'.$this->emailKey($request)),
            $this->apiLimit(60, 'ip:'.$request->ip()),
        ]);

        RateLimiter::for('api-register', fn (Request $request): Limit => $this->apiLimit(10, (string) $request->ip()));

        RateLimiter::for('api-lookup', fn (Request $request): Limit => $this->apiLimit(30, (string) $request->ip()));

        // Keyed by account, so guessing a code from many addresses is limited too.
        RateLimiter::for('api-verify-code', fn (Request $request): array => [
            $this->apiLimit(5, 'account:'.$this->accountKey($request)),
            $this->apiLimit(30, 'ip:'.$request->ip()),
        ]);

        RateLimiter::for('api-resend-code', fn (Request $request): array => [
            $this->apiLimit(3, 'account:'.$this->accountKey($request)),
            $this->apiLimit(10, 'ip:'.$request->ip()),
        ]);
    }

    /**
     * Build a per-minute limit answering with a message the apps can display.
     */
    private function apiLimit(int $maxAttempts, string $key): Limit
    {
        return Limit::perMinute($maxAttempts)
            ->by($key)
            ->response(fn (Request $request, array $headers): JsonResponse => response()->json([
                'message' => 'Trop de tentatives. Veuillez réessayer dans une minute.',
            ], 429, $headers));
    }

    /**
     * Identify the account targeted by a verification request: token first, then email.
     */
    private function accountKey(Request $request): string
    {
        return (string) (Auth::guard('api')->id() ?? $this->emailKey($request));
    }

    private function emailKey(Request $request): string
    {
        $email = $request->input('email');

        return is_string($email) ? mb_strtolower(trim($email)) : '';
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
