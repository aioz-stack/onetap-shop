<?php

namespace App\Providers;

use App\Services\Administration\SettingsService;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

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
        Model::preventLazyLoading(! $this->app->isProduction());

        RateLimiter::for('api', fn (Request $request) => Limit::perMinute(
            max(10, (int) app(SettingsService::class)->get('api', 'rate_limit_per_minute', 60))
        )->by($request->user()?->id ?: $request->ip()));

        RateLimiter::for('auth', fn (Request $request) => Limit::perMinute(10)->by(strtolower((string) $request->input('login', $request->input('email'))).'|'.$request->ip()));

        // Chat has its own budgets: open chat windows poll every few seconds, and that must never use up
        // the allowance for sending messages (plain `throttle:N,1` limits share one counter per user).
        $chatKey = fn (string $bucket) => fn (Request $request) => "chat-{$bucket}:".($request->user()?->id ?: $request->ip());
        RateLimiter::for('chat-sync', fn (Request $request) => Limit::perMinute(300)->by($chatKey('sync')($request)));
        RateLimiter::for('chat-send', fn (Request $request) => Limit::perMinute(40)->by($chatKey('send')($request)));
        RateLimiter::for('chat-start', fn (Request $request) => Limit::perMinute(15)->by($chatKey('start')($request)));
    }
}
