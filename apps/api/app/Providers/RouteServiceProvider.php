<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Support\Providers\RouteServiceProvider as ServiceProvider;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;

class RouteServiceProvider extends ServiceProvider
{
    /**
     * The path to your application's "home" route.
     *
     * Typically, users are redirected here after authentication.
     *
     * @var string
     */
    public const HOME = '/';

    /**
     * Define your route model bindings, pattern filters, and other route configuration.
     */
    public function boot(): void
    {
        RateLimiter::for('api', function (Request $request) {
            return Limit::perMinute((int) config('api.rate_limit_per_minute', 60))->by($request->user()?->id ?: $request->ip());
        });

        // Opt-in category budgets (config/api.php). Unconfigured = no extra limit. Keyed per user, falling back to the IP.
        foreach (array_keys((array) config('api.category_rate_limits', [])) as $category) {
            RateLimiter::for('api-'.$category, function (Request $request) use ($category) {
                $perMinute = config("api.category_rate_limits.$category");

                return $perMinute === null
                    ? Limit::none()
                    : Limit::perMinute((int) $perMinute)->by($request->user() ? 'user:'.$request->user()->id : 'ip:'.$request->ip());
            });
        }

        $this->routes(function () {
            Route::middleware('api')
                ->prefix('api')
                ->group(base_path('routes/api.php'));
        });
    }
}
