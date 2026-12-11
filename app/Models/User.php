<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;
use Laravel\Sanctum\PersonalAccessToken;

class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable;

    public const ROLE_ADMIN = 'admin';
    public const ROLE_OPERATOR = 'operator';
    public const ROLE_PASSENGER = 'passenger';

    public const SPECIAL_ADMIN_USERNAME = 'admin';
    public const SPECIAL_ADMIN_EMAIL = 'admin@sursea.example';

    protected $fillable = [
        'username',
        'name',
        'email',
        'password',
        'role',
        'contact',
        'address',
        'emergency_contact',
        'title',
        'department',
        'office',
        'business',
        'lantsa',
        'service',
        'seats',
        'route',
        'app_id',
        'approved',
        'application_status',
        'decision_note',
        'preferences',
    ];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'approved' => 'boolean',
            'seats' => 'integer',
            'preferences' => 'array',
        ];
    }

    /**
     * Canonicalize a Philippine mobile number to 09XXXXXXXXX for duplicate detection.
     */
    public static function canonicalizeContact(?string $value): string
    {
        $trimmed = trim((string) $value);
        if ($trimmed === '') {
            return '';
        }

        $digits = (string) preg_replace('/[\s-]+/', '', $trimmed);
        if (str_starts_with($digits, '+63') && strlen($digits) === 13) {
            return '0'.substr($digits, 3);
        }
        if (str_starts_with($digits, '63') && strlen($digits) === 12) {
            return '0'.substr($digits, 2);
        }

        return $digits;
    }

    protected static function booted(): void
    {
        static::saving(function (self $user): void {
            if (is_string($user->contact) && trim($user->contact) === '') {
                $user->contact = null;
            }
        });
    }

    public function documents(): HasMany
    {
        return $this->hasMany(OperatorDocument::class);
    }

    public function manifests(): HasMany
    {
        return $this->hasMany(Manifest::class);
    }

    public function cargos(): HasMany
    {
        return $this->hasMany(Cargo::class);
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(PassengerTransaction::class);
    }

    public function routeRequests(): HasMany
    {
        return $this->hasMany(RouteRequest::class);
    }

    public function isAdmin(): bool
    {
        return $this->role === self::ROLE_ADMIN;
    }

    public function isOperator(): bool
    {
        return $this->role === self::ROLE_OPERATOR;
    }

    public function isPassenger(): bool
    {
        return $this->role === self::ROLE_PASSENGER;
    }

    public function isSpecialAdmin(): bool
    {
        return $this->isAdmin() && (
            strtolower((string) $this->username) === self::SPECIAL_ADMIN_USERNAME
            || strtolower((string) $this->email) === self::SPECIAL_ADMIN_EMAIL
        );
    }

    /**
     * Role-scoped Sanctum token abilities for this account.
     *
     * @return array<int, string>
     */
    public function sanctumAbilities(): array
    {
        return match ($this->role) {
            self::ROLE_ADMIN => $this->isSpecialAdmin()
                ? ['role:admin', 'admin', 'special:admin']
                : ['role:admin', 'admin'],
            self::ROLE_OPERATOR => ['role:operator', 'operator'],
            default => ['role:passenger', 'passenger'],
        };
    }

    /**
     * Verify whether this user (and their active Sanctum token, if issued) is authorized for the given role.
     */
    public function hasRoleAbility(string $role): bool
    {
        $normalizedRole = strtolower(trim($role));
        if ($normalizedRole === '' || $this->role !== $normalizedRole) {
            return false;
        }

        $accessToken = $this->currentAccessToken();

        if (! $accessToken && function_exists('request') && request()) {
            $bearerToken = request()->bearerToken();
            if (is_string($bearerToken) && $bearerToken !== '') {
                $matchedToken = PersonalAccessToken::findToken($bearerToken);
                if (! $matchedToken || (int) $matchedToken->tokenable_id !== (int) $this->id || $matchedToken->tokenable_type !== self::class) {
                    return false;
                }
                $this->withAccessToken($matchedToken);
                $accessToken = $matchedToken;
            }
        }

        if (! $accessToken && function_exists('session') && session()->isStarted()) {
            $sessionUser = session('user');
            if (is_array($sessionUser) && (int) ($sessionUser['id'] ?? 0) === (int) $this->id) {
                $plainToken = $sessionUser['sanctum_token'] ?? null;
                $tokenId = $sessionUser['sanctum_token_id'] ?? null;

                if (is_string($plainToken) && $plainToken !== '') {
                    $matchedToken = PersonalAccessToken::findToken($plainToken);
                    if (! $matchedToken || (int) $matchedToken->tokenable_id !== (int) $this->id) {
                        return false;
                    }
                    $this->withAccessToken($matchedToken);
                    $accessToken = $matchedToken;
                } elseif ($tokenId !== null && $tokenId !== '') {
                    $matchedToken = $this->tokens()->find($tokenId);
                    if (! $matchedToken) {
                        return false;
                    }
                    $this->withAccessToken($matchedToken);
                    $accessToken = $matchedToken;
                }
            }
        }

        if ($accessToken) {
            if (isset($accessToken->expires_at) && $accessToken->expires_at instanceof \DateTimeInterface && now()->greaterThan($accessToken->expires_at)) {
                return false;
            }

            return $this->tokenCan('role:'.$normalizedRole) || $this->tokenCan($normalizedRole);
        }

        $abilities = $this->sanctumAbilities();

        return in_array('role:'.$normalizedRole, $abilities, true)
            || in_array($normalizedRole, $abilities, true);
    }
}
