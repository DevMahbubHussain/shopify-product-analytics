<?php

declare(strict_types=1);

namespace App\Providers;

use App\Enums\PlanTier;
use App\Mcp\Support\McpPrincipal;
use Carbon\CarbonInterval;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Laravel\Passport\Passport;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        Passport::ignoreRoutes();
    }

    public function boot(): void
    {
        // An https APP_URL means TLS ends at a proxy; some proxies and tunnels do not forward the scheme.
        URL::forceHttps(str_starts_with((string) config('app.url'), 'https://'));

        Passport::tokensExpireIn(CarbonInterval::hour());
        Passport::refreshTokensExpireIn(CarbonInterval::days(30));

        RateLimiter::for(
            's2s-ingestion', fn (Request $request): Limit => Limit::perMinute((int) config('services.s2s.ingestion_per_minute'))
                ->by((string) $request->attributes->get('shop_domain'))
        );

        RateLimiter::for('mcp-oauth', static function (Request $request): Limit {
            $ip = (string) $request->ip();

            return match (true) {
                $request->is('oauth/register') => Limit::perMinute(10)->by('mcp-oauth:register:'.$ip),
                $request->is('oauth/authorize') => Limit::perMinute(30)->by('mcp-oauth:authorize:'.$ip),
                default => Limit::perMinute(60)->by('mcp-oauth:'.$ip),
            };
        });

        RateLimiter::for(
            'mcp', static function (Request $request): array {
                /** @var McpPrincipal|null $principal */
                $principal = $request->attributes->get('mcp_principal');

                if ($principal === null) {
                    return [Limit::perMinute(60)->by((string) $request->ip())];
                }

                /** @var PlanTier $tier */
                $tier = $request->attributes->get('mcp_plan_tier') ?? PlanTier::Pro;

                return [
                    Limit::perMinute($tier->mcpRateLimitPerMinute())->by('mcp:conn:'.$principal->connectionId),
                    Limit::perHour($tier->mcpRateLimitPerHour())->by('mcp:shop:'.$principal->shopId),
                ];
            }
        );
    }
}
