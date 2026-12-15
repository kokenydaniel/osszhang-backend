<?php

namespace Tests\Feature;

use App\Integrations\Shopify\ShopifyClient;
use App\Models\BusinessOrder;
use App\Models\FeatureFlag;
use App\Models\LedgerEntry;
use App\Models\Saving;
use App\Services\AdminUserService;
use App\Support\FeatureFlags;
use App\Support\IntegrationUrlGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Concerns\PushTestHelpers;
use Tests\TestCase;

class SecurityHardeningTest extends TestCase
{
    use PushTestHelpers, RefreshDatabase;

    // --- IDOR -------------------------------------------------------------

    public function test_business_order_update_and_delete_are_household_scoped(): void
    {
        $victimHousehold = $this->makeHousehold();
        $order = BusinessOrder::create([
            'household_id' => $victimHousehold->id,
            'date' => '2026-12-01',
            'state' => 'KINT',
            'order_status' => 'Függőben',
            'customer_name' => 'Teszt Vásárló',
            'channel' => 'Webshop',
            'payment_method' => 'Kártya',
            'provider' => 'Nincs',
            'destination' => 'Szolgáltatónál parkol',
            'amount' => 1000,
        ]);

        $attacker = $this->makeUser($this->makeHousehold());
        Sanctum::actingAs($attacker);

        $this->putJson("/api/business-orders/{$order->id}", ['amount' => 1])
            ->assertNotFound();
        $this->deleteJson("/api/business-orders/{$order->id}")
            ->assertNotFound();
        $this->assertDatabaseHas('business_orders', ['id' => $order->id]);

        // The owning household can still delete it.
        $owner = $this->makeUser($victimHousehold);
        Sanctum::actingAs($owner);
        $this->deleteJson("/api/business-orders/{$order->id}")->assertNoContent();
        $this->assertDatabaseMissing('business_orders', ['id' => $order->id]);
    }

    public function test_ledger_entry_attachments_are_household_scoped_for_savings(): void
    {
        FeatureFlag::updateOrCreate(['key' => 'enable_attachments'], ['value' => true]);
        FeatureFlags::clearCache();

        $victimHousehold = $this->makeHousehold(['savings_enabled' => true]);
        $saving = Saving::create([
            'household_id' => $victimHousehold->id,
            'institution' => 'Teszt Bank',
            'currency' => 'HUF',
            'owner' => 'Teszt',
            'type' => Saving::TYPE_ACCOUNT,
        ]);
        $entry = LedgerEntry::create([
            'saving_id' => $saving->id,
            'date' => '2026-12-01',
            'amount' => 1000,
            'reason' => 'teszt',
        ]);
        $orphan = LedgerEntry::create([
            'date' => '2026-12-01',
            'amount' => 1000,
            'reason' => 'árva',
        ]);

        $attacker = $this->makeUser($this->makeHousehold());
        Sanctum::actingAs($attacker);

        $this->getJson("/api/ledger-entries/{$entry->id}/attachments")->assertNotFound();
        $this->getJson("/api/ledger-entries/{$orphan->id}/attachments")->assertNotFound();
    }

    // --- Rate limiting ------------------------------------------------------

    public function test_login_is_throttled_per_ip_and_username(): void
    {
        $user = $this->makeUser($this->makeHousehold(), ['username' => 'throttle_user']);

        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/login', [
                'username' => 'throttle_user',
                'password' => 'wrong-password',
            ])->assertUnprocessable();
        }

        $this->postJson('/api/login', [
            'username' => 'throttle_user',
            'password' => 'password',
        ])->assertStatus(429)->assertHeader('Retry-After');
    }

    public function test_register_is_throttled_per_ip(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/register', [
                'first_name' => 'Teszt',
                'last_name' => 'Felhasználó',
                'username' => 'reg_user_'.$i,
                'email' => 'reg_user_'.$i.'@pelda.hu',
                'password' => 'long-enough-password',
                'password_confirmation' => 'long-enough-password',
                'household_name' => 'Teszt háztartás '.$i,
            ])->assertStatus(202)->assertJsonPath('status', 'waitlisted');
        }

        $this->postJson('/api/register', [
            'first_name' => 'Teszt',
            'last_name' => 'Felhasználó',
            'username' => 'reg_user_6',
            'email' => 'reg_user_6@pelda.hu',
            'password' => 'long-enough-password',
            'password_confirmation' => 'long-enough-password',
            'household_name' => 'Teszt háztartás 6',
        ])->assertStatus(429)->assertHeader('Retry-After');
    }

    public function test_ai_and_help_routes_have_throttle_middleware(): void
    {
        $middlewareByUri = collect(app('router')->getRoutes())
            ->mapWithKeys(fn ($route) => [$route->uri() => $route->gatherMiddleware()]);

        $this->assertContains('throttle:help-assistant', $middlewareByUri['api/help/assistant']);
        $this->assertContains('throttle:ai', $middlewareByUri['api/ai/query']);
        $this->assertContains('throttle:ai-generate', $middlewareByUri['api/ai/query']);
        $this->assertContains('throttle:login', $middlewareByUri['api/login']);
        $this->assertContains('throttle:register', $middlewareByUri['api/register']);
    }

    // --- Tokens & passwords -------------------------------------------------

    public function test_existing_short_password_can_still_log_in(): void
    {
        $this->makeUser($this->makeHousehold(), [
            'username' => 'short_pw_user',
            'password' => Hash::make('password'), // 8 chars, pre-hardening
        ]);

        $this->postJson('/api/login', [
            'username' => 'short_pw_user',
            'password' => 'password',
        ])->assertOk()->assertJsonStructure(['access_token']);
    }

    public function test_register_requires_twelve_character_password(): void
    {
        $this->postJson('/api/register', [
            'first_name' => 'Teszt',
            'last_name' => 'Felhasználó',
            'username' => 'short_reg',
            'password' => 'short12345', // 10 chars
            'password_confirmation' => 'short12345',
            'household_name' => 'Teszt',
        ])->assertUnprocessable()->assertJsonValidationErrors('password');
    }

    public function test_change_password_requires_current_and_revokes_other_tokens(): void
    {
        $user = $this->makeUser($this->makeHousehold(), [
            'password' => Hash::make('current-password'),
        ]);
        $current = $user->createToken('current');
        $other = $user->createToken('other-device');
        $headers = ['Authorization' => 'Bearer '.$current->plainTextToken];

        // Wrong current password.
        $this->withHeaders($headers)->postJson('/api/me/change-password', [
            'current_password' => 'not-the-password',
            'password' => 'brand-new-password',
            'password_confirmation' => 'brand-new-password',
        ])->assertUnprocessable()->assertJsonValidationErrors('current_password');

        // Too short new password.
        $this->withHeaders($headers)->postJson('/api/me/change-password', [
            'current_password' => 'current-password',
            'password' => 'short12345',
            'password_confirmation' => 'short12345',
        ])->assertUnprocessable()->assertJsonValidationErrors('password');

        // Correct change: other token revoked, current token kept.
        $this->withHeaders($headers)->postJson('/api/me/change-password', [
            'current_password' => 'current-password',
            'password' => 'brand-new-password',
            'password_confirmation' => 'brand-new-password',
        ])->assertOk();

        $this->assertDatabaseHas('personal_access_tokens', ['id' => $current->accessToken->id]);
        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $other->accessToken->id]);
        $this->assertTrue(Hash::check('brand-new-password', $user->fresh()->password));
    }

    public function test_sanctum_tokens_expire_after_thirty_days(): void
    {
        $this->assertSame(60 * 24 * 30, (int) config('sanctum.expiration'));

        $user = $this->makeUser($this->makeHousehold());
        $token = $user->createToken('old');
        $token->accessToken->forceFill(['created_at' => now()->subDays(31)])->save();

        $this->withHeaders(['Authorization' => 'Bearer '.$token->plainTextToken])
            ->getJson('/api/me')
            ->assertUnauthorized();
    }

    public function test_login_prunes_expired_tokens_and_caps_token_count(): void
    {
        $user = $this->makeUser($this->makeHousehold(), [
            'username' => 'prune_user',
            'password' => Hash::make('long-enough-password'),
        ]);

        $expired = $user->createToken('expired');
        $expired->accessToken->forceFill(['created_at' => now()->subDays(31)])->save();
        for ($i = 0; $i < 12; $i++) {
            $user->createToken('device-'.$i);
        }

        $this->postJson('/api/login', [
            'username' => 'prune_user',
            'password' => 'long-enough-password',
        ])->assertOk();

        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $expired->accessToken->id]);
        $this->assertLessThanOrEqual(10, $user->tokens()->count());
    }

    public function test_impersonation_token_expires_within_an_hour(): void
    {
        $admin = $this->makeUser($this->makeHousehold(), ['lifetime_admin' => true]);
        $target = $this->makeUser($this->makeHousehold());

        app(AdminUserService::class)->impersonate($admin, $target, Request::create('/'));

        $token = $target->tokens()->latest('id')->first();
        $this->assertNotNull($token->expires_at);
        $this->assertTrue($token->expires_at->between(now()->addMinutes(50), now()->addMinutes(70)));
    }

    // --- Shopify SSRF ---------------------------------------------------------

    public function test_shopify_host_normalization_allowlist(): void
    {
        $this->assertSame('bolt-neve.myshopify.com', IntegrationUrlGuard::normalizeShopifyHost('bolt-neve.myshopify.com'));
        $this->assertSame('bolt-neve.myshopify.com', IntegrationUrlGuard::normalizeShopifyHost('https://Bolt-Neve.myshopify.com/admin'));
        $this->assertNull(IntegrationUrlGuard::normalizeShopifyHost('https://evil.example.com'));
        $this->assertNull(IntegrationUrlGuard::normalizeShopifyHost('bolt.myshopify.com.evil.example.com'));
        $this->assertNull(IntegrationUrlGuard::normalizeShopifyHost('169.254.169.254'));
        $this->assertNull(IntegrationUrlGuard::normalizeShopifyHost('localhost'));
        $this->assertNull(IntegrationUrlGuard::normalizeShopifyHost('https://user:pass@evil.example.com'));
    }

    public function test_shopify_client_refuses_non_shopify_host_without_calling_out(): void
    {
        Http::fake();
        $client = new ShopifyClient;
        $client->setCredentials('169.254.169.254/latest/meta-data', 'token');

        try {
            $client->getOrders();
            $this->fail('Expected InvalidArgumentException');
        } catch (\InvalidArgumentException) {
            Http::assertNothingSent();
        }
    }

    public function test_shopify_client_calls_normalized_host(): void
    {
        Http::fake([
            'bolt.myshopify.com/*' => Http::response(['orders' => [['id' => 1]]]),
        ]);
        $client = new ShopifyClient;
        $client->setCredentials('https://bolt.myshopify.com/admin', 'token');

        $this->assertSame([['id' => 1]], $client->getOrders());
        Http::assertSent(fn ($request) => str_starts_with(
            $request->url(),
            'https://bolt.myshopify.com/admin/api/2024-01/orders.json'
        ));
    }

    public function test_household_update_validates_and_normalizes_shopify_url(): void
    {
        $user = $this->makeUser($this->makeHousehold());
        Sanctum::actingAs($user);

        $this->putJson('/api/household', ['shopify_shop_url' => 'https://169.254.169.254'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('shopify_shop_url');

        $this->putJson('/api/household', ['shopify_shop_url' => 'https://Bolt.myshopify.com/admin'])
            ->assertOk();
        $this->assertSame('bolt.myshopify.com', $user->household->fresh()->shopify_shop_url);
    }

    public function test_woocommerce_url_must_be_public(): void
    {
        $this->assertTrue(IntegrationUrlGuard::isPublicHttpUrl('https://shop.example.com'));
        $this->assertFalse(IntegrationUrlGuard::isPublicHttpUrl('http://127.0.0.1/admin'));
        $this->assertFalse(IntegrationUrlGuard::isPublicHttpUrl('http://192.168.1.1'));
        $this->assertFalse(IntegrationUrlGuard::isPublicHttpUrl('http://localhost:8080'));
        $this->assertFalse(IntegrationUrlGuard::isPublicHttpUrl('file:///etc/passwd'));
    }
}
