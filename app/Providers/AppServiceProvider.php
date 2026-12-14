<?php

namespace App\Providers;

use App\Models\Debt;
use App\Models\Saving;
use App\Models\Transaction;
use App\Models\Wallet;
use App\Policies\DebtPolicy;
use App\Policies\SavingPolicy;
use App\Policies\TransactionPolicy;
use App\Policies\WalletPolicy;
use App\Listeners\SyncHouseholdFromStripeWebhook;
use App\Services\BillingService;
use App\Services\PushNotifications\PushSender;
use App\Services\PushNotifications\WebPushSender;
use App\Support\StorageDisk;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\ServiceProvider;
use Laravel\Cashier\Events\WebhookHandled;
use Laravel\Passkeys\Passkeys;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(BillingService::class, fn () => BillingService::make());
        $this->app->bind(PushSender::class, WebPushSender::class);

        // Passkeys: use the package's actions (WebAuthn verification via
        // web-auth/webauthn-lib) but not its session-cookie routes — this
        // is a Sanctum token API and the PWA is on another origin. Our
        // endpoints are in routes/api.php (PasskeyController) with
        // cache-stored single-use challenges. ignoreRoutes() must run in
        // register(), before the package provider boots.
        Passkeys::ignoreRoutes();
        Passkeys::useUserModel(\App\Models\User::class);
        Passkeys::usePasskeyModel(\App\Models\Passkey::class);
    }

    public function boot(): void
    {
        StorageDisk::applyRuntimeConfig();
        config(['filesystems.default' => StorageDisk::default()]);

        Storage::forgetDisk('s3');

        Event::listen(WebhookHandled::class, SyncHouseholdFromStripeWebhook::class);

        $this->configureRateLimiting();

        Gate::policy(Wallet::class, WalletPolicy::class);
        Gate::policy(Transaction::class, TransactionPolicy::class);
        Gate::policy(Saving::class, SavingPolicy::class);
        Gate::policy(Debt::class, DebtPolicy::class);
    }

    private function configureRateLimiting(): void
    {
        // Behind Fly.io the real client IP arrives in Fly-Client-IP (set by
        // fly-proxy, not spoofable through it); fall back to the request IP
        // (which itself honours X-Forwarded-For via trusted proxies).
        $clientIp = function (Request $request): string {
            $flyIp = (string) $request->header('Fly-Client-IP', '');

            return filter_var($flyIp, FILTER_VALIDATE_IP) !== false
                ? $flyIp
                : (string) $request->ip();
        };

        $tooMany = fn (Request $request, array $headers) => response()->json([
            'message' => 'Túl sok próbálkozás. Kérlek, várj egy kicsit, majd próbáld újra.',
        ], 429, $headers);

        RateLimiter::for('login', function (Request $request) use ($clientIp, $tooMany) {
            $username = Str::lower(trim((string) $request->input('username', '')));

            return [
                Limit::perMinute(5)
                    ->by('login:'.$clientIp($request).'|'.$username)
                    ->response($tooMany),
                // Slow down distributed guessing against one account too.
                Limit::perMinute(20)
                    ->by('login-user:'.$username)
                    ->response($tooMany),
            ];
        });

        RateLimiter::for('register', fn (Request $request) => Limit::perHour(5)
            ->by('register:'.$clientIp($request))
            ->response($tooMany));

        // Public passkey login (options + verify share the bucket, keyed
        // by client IP like password login; usernameless, so no username
        // component). Assertions cannot be guessed, this only stops
        // challenge-farming / abuse.
        RateLimiter::for('passkey-login', fn (Request $request) => Limit::perMinute(10)
            ->by('passkey-login:'.$clientIp($request))
            ->response($tooMany));

        // Authenticated passkey management (register/delete/list).
        RateLimiter::for('passkey-manage', fn (Request $request) => Limit::perMinute(20)
            ->by('passkey-manage:'.($request->user()?->id ?? $clientIp($request)))
            ->response($tooMany));

        RateLimiter::for('help-assistant', fn (Request $request) => Limit::perMinute(20)
            ->by('help:'.($request->user()?->id ?? $clientIp($request)))
            ->response($tooMany));

        // All premium-AI endpoints (dashboard loads several GET widgets).
        RateLimiter::for('ai', fn (Request $request) => Limit::perMinute(30)
            ->by('ai:'.($request->user()?->id ?? $clientIp($request)))
            ->response($tooMany));

        // Stricter cap for the POST endpoints that actually call the model.
        RateLimiter::for('ai-generate', fn (Request $request) => Limit::perMinute(10)
            ->by('ai-generate:'.($request->user()?->id ?? $clientIp($request)))
            ->response($tooMany));

        // Bank sync actions each call Enable Banking (and the bank);
        // 10/minute per user is plenty for connect/sync/disconnect.
        RateLimiter::for('bank-sync', fn (Request $request) => Limit::perMinute(10)
            ->by('bank-sync:'.($request->user()?->id ?? $clientIp($request)))
            ->response($tooMany));
    }
}
