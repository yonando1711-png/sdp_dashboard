<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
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
        // Dedicated rate limiters per secondary module password route so attempts do not collide across modules
        foreach (['lor-auth', 'crm-auth', 'surat-kuasa-auth', 'disposal-auth'] as $limiter) {
            RateLimiter::for($limiter, function (Request $request) use ($limiter) {
                $key = $limiter . ':' . ($request->user()?->getAuthIdentifier() ?? 'guest') . '|' . $request->ip();

                return Limit::perMinutes(5, 5)->by($key);
            });
        }
    }
}
