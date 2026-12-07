<?php

namespace App\Models;

use App\Enums\AccountStatus;
use App\Enums\AdminType;
use App\Models\Concerns\HasPhoneNumbers;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Log;
use Spatie\Permission\Exceptions\PermissionDoesNotExist;
use Spatie\Permission\Traits\HasRoles;

class Admin extends Authenticatable implements FilamentUser
{
    use HasFactory, HasPhoneNumbers, HasRoles, Notifiable, SoftDeletes;

    protected string $guard_name = 'admin';

    protected $fillable = [
        'name',
        'first_name',
        'last_name',
        'locale',
        'email',
        'email_verified_at',
        'password',
        'type',
        'status',
        'department',
        'job_title',
        'two_factor_enabled',
        'last_login_at',
    ];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'email_verified_at' => 'datetime',
            'type' => AdminType::class,
            'status' => AccountStatus::class,
            'two_factor_enabled' => 'boolean',
            'last_login_at' => 'datetime',
        ];
    }

    public function getDisplayNameAttribute(): string
    {
        if ($this->first_name || $this->last_name) {
            return trim("{$this->first_name} {$this->last_name}");
        }

        return $this->name ?? '';
    }

    public function canAccessPanel(Panel $panel): bool
    {
        return $this->status === AccountStatus::Active;
    }

    /**
     * Whether this admin holds a permission, treating a permission that does
     * not exist yet as "no".
     *
     * Spatie's hasPermissionTo() throws PermissionDoesNotExist for an unknown
     * name. That is the right default for application code, but authorization
     * is checked on every dashboard request, and a permission added in code
     * does not exist in the database until the permission seeder has run. On
     * the deploy in between, the raw call would turn every affected page into a
     * 500 instead of a clean 403.
     *
     * Answering "no" is also the semantically correct answer: a permission that
     * does not exist cannot have been granted to anybody. This fails closed —
     * it can only ever deny access, never grant it.
     *
     * Failing closed is right; failing SILENTLY is what hid a real defect for
     * a whole release. Two finance permissions existed in the policies and in
     * no database, so the actions they guard rendered for nobody and nothing
     * anywhere said so. The warning below is the difference between a feature
     * that is switched off and a feature that has vanished — it names the
     * permission and the fix, and the catalogue is additive, so acting on it
     * is safe. The guard is still closed either way.
     */
    public function holdsPermission(string $permission): bool
    {
        try {
            return $this->hasPermissionTo($permission);
        } catch (PermissionDoesNotExist) {
            Log::warning('Authorization checked an unknown permission; every holder is denied until the catalogue is synchronised.', [
                'permission' => $permission,
                'guard' => $this->guard_name,
                'remedy' => 'php artisan permissions:sync',
            ]);

            return false;
        }
    }

    public function fcmTokens(): MorphMany
    {
        return $this->morphMany(FcmToken::class, 'tokenable');
    }
}
