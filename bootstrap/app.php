<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // The app runs behind the Fly.io proxy, which is the only public
        // entry point, so forwarded headers can be trusted. This makes
        // $request->ip() (rate limiting, audit logs) see the real client.
        // Override with TRUSTED_PROXIES (comma-separated IPs/CIDRs) if the
        // deployment topology changes.
        $trustedProxies = env('TRUSTED_PROXIES', '*');
        $middleware->trustProxies(at: $trustedProxies === '*'
            ? '*'
            : array_values(array_filter(array_map('trim', explode(',', (string) $trustedProxies)))));

        $middleware->validateCsrfTokens(except: [
            'stripe/*',
        ]);

        $middleware->alias([
            'household.editor' => \App\Http\Middleware\EnsureHouseholdEditor::class,
            'premium.ai' => \App\Http\Middleware\EnsurePremiumAiFeature::class,
            'platform.admin' => \App\Http\Middleware\EnsurePlatformAdmin::class,
            'platform.feature' => \App\Http\Middleware\EnsurePlatformFeature::class,
            'tier.module' => \App\Http\Middleware\EnsureTierModuleAccess::class,
            'tier.feature' => \App\Http\Middleware\EnsureTierFeatureAccess::class,
            'cron.secret' => \App\Http\Middleware\VerifyCronSecret::class,
        ]);

        $middleware->api(prepend: [
            \App\Http\Middleware\CheckMaintenanceMode::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {

    })->create();
