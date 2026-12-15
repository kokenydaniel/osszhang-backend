<?php

namespace App\Models;

use Laravel\Sanctum\HasApiTokens;
use Laravel\Cashier\Billable;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use NotificationChannels\WebPush\HasPushSubscriptions;
use Laravel\Passkeys\Contracts\PasskeyUser;
use Laravel\Passkeys\PasskeyAuthenticatable;

class User extends Authenticatable implements PasskeyUser
{
    protected $fillable = [
        'first_name',
        'last_name',
        'username',
        'email',
        'email_verified_at',
        'password',
        'must_change_password',
        'household_id',
        'role',
        'permissions',
        'lifetime_admin',
        'is_active',
        'last_login_at',
    ];
    protected $hidden = ['password', 'remember_token'];

    use HasApiTokens, Billable, HasFactory, HasPushSubscriptions, Notifiable, PasskeyAuthenticatable;

    /** Shown in the authenticator UI (Face ID prompt / account picker). */
    public function getPasskeyDisplayName(): string
    {
        $name = trim(($this->first_name ?? '').' '.($this->last_name ?? ''));

        return $name !== '' ? $name : (string) $this->username;
    }

    /** Account identifier shown under the display name in authenticator UIs. */
    public function getPasskeyUsername(): string
    {
        return (string) ($this->email ?: $this->username);
    }

    public function household()
    {
        return $this->belongsTo(Household::class);
    }

    public function ownedWallets()
    {
        return $this->hasMany(Wallet::class, 'owner_id');
    }

    public function pushPreference()
    {
        return $this->hasOne(UserPushPreference::class);
    }

    public function pushNotificationDeliveries()
    {
        return $this->hasMany(PushNotificationDelivery::class);
    }

    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'must_change_password' => 'boolean',
            'permissions' => 'array',
            'role' => 'string',
            'lifetime_admin' => 'boolean',
            'is_active' => 'boolean',
            'last_login_at' => 'datetime',
            'email_verified_at' => 'datetime',
        ];
    }
}
