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
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;

class AuthService
{
    public function __construct(private readonly WalletService $walletService) {}

    /**
     * Create a brand-new household and its owner (role: admin).
     *
     * Public registration no longer calls this directly: it lands on
     * the waitlist first (see WaitlistService), and only a platform
     * admin approval creates the account, reusing the stored
     * password hash. $passwordHash must already be hashed.
     */
    public function createHouseholdOwner(array $validated, string $passwordHash): User
    {
        $email = isset($validated['email']) && $validated['email'] ? Str::lower(trim($validated['email'])) : null;
        $username = !empty($validated['username']) && ! User::where('username', Username::normalize($validated['username']))->exists()
            ? Username::normalize($validated['username'])
            : Username::uniqueFromBase(Username::fromEmail((string) $email));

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

        return User::create([
            'first_name' => $validated['first_name'],
            'last_name' => $validated['last_name'] ?? '',
            'username' => $username,
            'email' => $email,
            // Already a bcrypt hash; the model's hashed cast leaves
            // pre-hashed values untouched.
            'password' => $passwordHash,
            'must_change_password' => false,
            'household_id' => $household->id,
            'role' => 'admin',
            'permissions' => AccessControl::MODULES,
        ]);
    }

    public function login(string $username, string $password): array
    {
        $identifier = Str::lower(trim($username));
        $user = str_contains($identifier, '@')
            ? User::where('email', $identifier)->first()
            : User::where('username', Username::normalize($identifier))->first();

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
        if ($request->has('email')) {
            $newEmail = $request->filled('email') ? Str::lower(trim((string) $request->input('email'))) : null;
            if ($newEmail !== ($user->email ? Str::lower($user->email) : null)) {
                $this->assertCurrentPassword($user, (string) $request->input('current_password', ''));
                if ($newEmail && User::where('email', $newEmail)->where('id', '!=', $user->id)->exists()) {
                    throw ValidationException::withMessages(['email' => ['Ez az e-mail cím már foglalt.']]);
                }
                $data['email'] = $newEmail;
                $data['email_verified_at'] = null;
            }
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
            'email' => $user->email,
            'must_change_password' => (bool) $user->must_change_password,
        ];
    }

    public function forgotPassword(string $email): array
    {
        $email = Str::lower(trim($email));
        $mailConfigured = HouseholdInvitationService::mailConfigured();
        $user = User::where('email', $email)->first();
        if ($user && $mailConfigured) {
            $token = Str::random(64);
            DB::table('password_reset_tokens')->updateOrInsert(['email' => $email], ['token' => Hash::make($token), 'created_at' => now()]);
            $base = rtrim((string) env('FRONTEND_URL', 'https://osszhang.vercel.app'), '/');
            $url = $base.'/reset-password?token='.urlencode($token).'&email='.urlencode($email);
            try { Mail::raw("Jelszó-visszaállítás. A link 1 óráig érvényes és egyszer használható:\n".$url, fn ($m) => $m->to($email)->subject('Jelszó-visszaállítás')); } catch (\Throwable) { $mailConfigured = false; }
        }
        return ['message' => $mailConfigured ? 'Ha létezik fiók ezzel az e-mail címmel, elküldtük a visszaállító linket.' : 'Az e-mail küldés még nincs beállítva, ezért visszaállító linket most nem tudunk küldeni. A tulajdonos segíthet új jelszót adni.', 'mail_configured' => $mailConfigured];
    }

    public function resetPassword(string $email, string $token, string $password): array
    {
        $email = Str::lower(trim($email));
        $row = DB::table('password_reset_tokens')->where('email', $email)->first();
        if (! $row || ! $row->created_at || now()->diffInMinutes($row->created_at) > 60 || ! Hash::check($token, $row->token)) {
            throw ValidationException::withMessages(['token' => ['A visszaállító link lejárt vagy érvénytelen. Kérj újat.']]);
        }
        $user = User::where('email', $email)->first();
        if (! $user) throw ValidationException::withMessages(['email' => ['A visszaállító link érvénytelen.']]);
        DB::transaction(function () use ($user, $email, $password) {
            $user->update(['password' => Hash::make($password), 'must_change_password' => false]);
            $user->tokens()->delete();
            DB::table('password_reset_tokens')->where('email', $email)->delete();
        });
        return ['message' => 'Új jelszó beállítva. Jelentkezz be az új jelszóval.'];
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
