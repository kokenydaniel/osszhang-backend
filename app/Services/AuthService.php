<?php

namespace App\Services;

use App\Http\Resources\HouseholdResource;
use App\Http\Resources\UserResource;
use App\Models\Household;
use App\Models\User;
use App\Support\AccessControl;
use App\Support\FeatureFlags;
use App\Support\PlatformSettings;
use App\Support\ProductUpdates;
use App\Support\SystemAnnouncements;
use App\Support\Username;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;

class AuthService
{
    public function __construct(private readonly WalletService $walletService) {}

    public function register(array $validated): array
    {
        $username = Username::normalize($validated['username']);

        $cleanName = preg_replace('/[^A-Za-z0-9]/', '', $validated['household_name']);
        if (empty($cleanName)) {
            $cleanName = 'PILOT';
        }
        $inviteCode = strtoupper(substr($cleanName, 0, 5)).rand(100, 999);
        while (Household::where('invite_code', $inviteCode)->exists()) {
            $inviteCode = strtoupper(substr($cleanName, 0, 5)).rand(100, 999);
        }

        $household = Household::create([
            'name' => $validated['household_name'],
            'invite_code' => $inviteCode,
            'budget_enabled' => true,
            'savings_enabled' => false,
            'debts_enabled' => false,
            'utilities_enabled' => false,
            'meters_enabled' => false,
            'business_enabled' => false,
            'business_name' => '',
            'utility_split_enabled' => false,
            'categories' => [
                'Fizetés',
                'Élelmiszer',
                'Rezsi',
            ],
        ]);

        $user = User::create([
            'first_name' => $validated['first_name'],
            'last_name' => $validated['last_name'],
            'username' => $username,
            'password' => Hash::make($validated['password']),
            'must_change_password' => false,
            'household_id' => $household->id,
            'role' => 'admin',
            'permissions' => ['budget'],
        ]);

        $token = $user->createToken('auth_token')->plainTextToken;

        return [
            'access_token' => $token,
            'token_type' => 'Bearer',
            'user' => $this->buildAuthPayload($user),
        ];
    }

    public function login(string $username, string $password): array
    {
        $normalized = Username::normalize($username);
        $user = User::where('username', $normalized)->first();

        if (! $user || ! Hash::check($password, $user->password)) {
            throw ValidationException::withMessages([
                'username' => ['A megadott adatok nem egyeznek.'],
            ]);
        }

        if (! $user->is_active) {
            throw ValidationException::withMessages([
                'username' => ['A fiók inaktív.'],
            ]);
        }

        $user->update(['last_login_at' => now()]);

        $token = $user->createToken('auth_token')->plainTextToken;
        $this->pruneTokens($user);

        return [
            'access_token' => $token,
            'token_type' => 'Bearer',
            'user' => $this->buildAuthPayload($user),
        ];
    }

    /**
     * Issue a Sanctum token after a verified passkey assertion.
     * Identical payload and token hygiene to password login, so the
     * frontend cannot (and need not) tell the two apart. Password
     * login remains available as fallback at all times.
     */
    public function loginWithPasskey(User $user): array
    {
        if (! $user->is_active) {
            throw ValidationException::withMessages([
                'credential' => ['A fiók inaktív.'],
            ]);
        }

        $user->update(['last_login_at' => now()]);

        $token = $user->createToken('auth_token')->plainTextToken;
        $this->pruneTokens($user);

        return [
            'access_token' => $token,
            'token_type' => 'Bearer',
            'user' => $this->buildAuthPayload($user),
        ];
    }

    public function logout(User $user): void
    {
        $user->currentAccessToken()->delete();
    }

    public function me(User $user): array
    {
        return $this->buildAuthPayload($user);
    }

    public function updateProfile(User $user, Request $request): array
    {
        $data = [];
        if ($request->has('firstName')) {
            $data['first_name'] = $request->firstName;
        }
        if ($request->has('lastName')) {
            $data['last_name'] = $request->lastName;
        }
        $passwordChanged = false;
        if ($request->filled('password')) {
            $this->assertCurrentPassword($user, (string) $request->input('current_password', ''));
            $data['password'] = Hash::make($request->password);
            $data['must_change_password'] = false;
            $passwordChanged = true;
        }

        $user->update($data);

        if ($passwordChanged) {
            $this->revokeOtherTokens($user);
        }

        return [
            'firstName' => $user->first_name,
            'lastName' => $user->last_name,
            'username' => $user->username,
            'must_change_password' => (bool) $user->must_change_password,
        ];
    }

    public function changePassword(User $user, string $currentPassword, string $password): array
    {
        $this->assertCurrentPassword($user, $currentPassword);

        $user->update([
            'password' => Hash::make($password),
            'must_change_password' => false,
        ]);

        // A password change signs out every other device/session; the
        // token used for this request stays valid.
        $this->revokeOtherTokens($user);

        return [
            'message' => 'Jelszó sikeresen megváltoztatva.',
            'must_change_password' => false,
        ];
    }

    private function assertCurrentPassword(User $user, string $currentPassword): void
    {
        if ($currentPassword === '' || ! Hash::check($currentPassword, $user->password)) {
            throw ValidationException::withMessages([
                'current_password' => ['A jelenlegi jelszó nem helyes.'],
            ]);
        }
    }

    private function revokeOtherTokens(User $user): void
    {
        $current = $user->currentAccessToken();

        $user->tokens()
            ->when(
                $current instanceof PersonalAccessToken,
                fn ($query) => $query->where('id', '!=', $current->id),
            )
            ->delete();
    }

    /**
     * Drop tokens that are past the configured Sanctum expiration and cap
     * the number of live tokens per user (multi-device stays possible;
     * only the oldest sessions beyond the cap are signed out).
     */
    private function pruneTokens(User $user): void
    {
        $expirationMinutes = (int) config('sanctum.expiration', 0);
        if ($expirationMinutes > 0) {
            $user->tokens()
                ->where('created_at', '<', now()->subMinutes($expirationMinutes))
                ->delete();
        }

        $maxTokens = max(1, (int) config('sanctum.max_tokens_per_user', 10));
        $keepIds = $user->tokens()
            ->orderByDesc('id')
            ->limit($maxTokens)
            ->pluck('id');

        $user->tokens()->whereNotIn('id', $keepIds)->delete();
    }

    public function buildAuthPayload(User $user): array
    {
        if ($user->household_id && ! $user->relationLoaded('household')) {
            $user->load('household.users');
        } elseif ($user->relationLoaded('household') && $user->household && ! $user->household->relationLoaded('users')) {
            $user->household->load('users');
        }

        return array_merge(
            (new UserResource($user))->resolve(),
            [
                'lifetime_admin' => (bool) $user->lifetime_admin,
                'lifetimeAdmin' => (bool) $user->lifetime_admin,
                'effective_tier' => AccessControl::effectiveTier($user),
                'effectiveTier' => AccessControl::effectiveTier($user),
                'billing_tier' => AccessControl::billingTier($user),
                'billingTier' => AccessControl::billingTier($user),
                'beta_mode' => PlatformSettings::isBetaMode(),
                'betaMode' => PlatformSettings::isBetaMode(),
                'platform_feature_flags' => FeatureFlags::allEnabled(),
                'platformFeatureFlags' => FeatureFlags::allEnabled(),
                'system_announcement' => SystemAnnouncements::active(),
                'systemAnnouncement' => SystemAnnouncements::active(),
                ...($pendingUpdate = ProductUpdates::pendingForUser($user)) !== null
                    ? [
                        'pending_product_update' => $pendingUpdate,
                        'pendingProductUpdate' => $pendingUpdate,
                    ]
                    : [
                        'pending_product_update' => null,
                        'pendingProductUpdate' => null,
                    ],
                'wallets' => $this->walletService->listAccessible($user),
                'household' => $user->household
                    ? (new HouseholdResource($user->household))->resolve()
                    : null,
            ],
        );
    }
}
