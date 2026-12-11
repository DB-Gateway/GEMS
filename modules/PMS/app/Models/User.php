<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable, SoftDeletes;

    public const DEFAULT_PASSWORD = 'Gateway@2026';

    public const ROLE_DEFAULT_PASSWORDS = [
        'admin' => 'GatewayAdmin@2026',
        'pm_manager' => 'GatewayManager@2026',
        'pm_admin' => 'GatewayPMAdmin@2026',
        'dial_a' => 'GatewayDialA@2026',
        'dealer' => 'GatewayDealer@2026',
    ];

    public static function defaultPasswordForRole(?string $role): string
    {
        return self::ROLE_DEFAULT_PASSWORDS[$role] ?? self::DEFAULT_PASSWORD;
    }

    /**
     * @return list<string>
     */
    public static function allDefaultPasswords(): array
    {
        return array_values(array_unique([
            self::DEFAULT_PASSWORD,
            ...array_values(self::ROLE_DEFAULT_PASSWORDS),
        ]));
    }

    public const ROLES = [
        'admin' => 'Administrator',
        'pm_manager' => 'PM Manager',
        'pm_admin' => 'PM Admin',
        'dial_a' => 'Dial-A',
        'dealer' => 'Dealer',
    ];

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'dealer_id',
        'name',
        'username',
        'designation',
        'role',
        'area',
        'is_active',
        'password',
        'must_change_password',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'must_change_password' => 'boolean',
            'password' => 'hashed',
        ];
    }

    public function dealer()
    {
        return $this->belongsTo(Dealer::class);
    }

    public function submittedRequests()
    {
        return $this->hasMany(PropertyRequest::class, 'submitted_by');
    }

    public function assignedRequests()
    {
        return $this->hasMany(PropertyRequest::class, 'assigned_support_id');
    }

    public function isAdmin(): bool
    {
        return $this->role === 'admin';
    }

    public function isSupport(): bool
    {
        return $this->isDialA();
    }

    public function isDialLead(): bool
    {
        return $this->isDialA();
    }

    public function isHandyman(): bool
    {
        return false;
    }

    public function isDialA(): bool
    {
        return in_array($this->role, ['dial_a', 'pm_support', 'dial_lead']);
    }

    public function isRepresentative(): bool
    {
        return false;
    }

    public function isManager(): bool
    {
        return in_array($this->role, ['pm_manager', 'pm_admin'], true);
    }

    public function isDealer(): bool
    {
        return $this->role === 'dealer';
    }

    public function canEditRequestPriority(): bool
    {
        return $this->role === 'pm_manager';
    }

    public function isPmManager(): bool
    {
        return $this->role === 'pm_manager';
    }

    public function isVisminManager(): bool
    {
        return $this->isPmManager() && (
            in_array($this->area, ['VISMIN', 'VisMin', 'Visayas', 'Mindanao'], true)
            || str_contains(strtolower((string) $this->username), 'vismin')
            || str_contains(strtolower((string) $this->username), 'visayas')
        );
    }

    public function isNcrManager(): bool
    {
        return $this->isPmManager() && (
            in_array($this->area, ['NCR', 'Metro Manila'], true)
            || in_array(strtolower((string) $this->username), ['propertymanagement', 'pmmanager', 'pm.manager'], true)
            || (! $this->isVisminManager() && $this->area !== 'Luzon')
        );
    }

    public function isLuzonManager(): bool
    {
        return $this->isPmManager() && ! $this->isVisminManager() && ! $this->isNcrManager();
    }

    public function managedArea(): ?string
    {
        if ($this->isVisminManager()) {
            return 'VISMIN';
        }
        if ($this->isNcrManager()) {
            return 'NCR';
        }
        if ($this->isLuzonManager()) {
            return 'Luzon';
        }
        return null;
    }

    public function getEffectiveAreaAttribute(): ?string
    {
        return $this->area ?: $this->dealer?->area;
    }

    public function canUndoWorkflow(): bool
    {
        return $this->isAdmin() || $this->isPmManager();
    }

    public function canManageDealers(): bool
    {
        return $this->isManager() || $this->isAdmin();
    }

    public function getRoleLabelAttribute(): string
    {
        return match ($this->role) {
            'admin' => 'Administrator',
            'pm_manager' => 'PM Manager',
            'pm_admin' => 'PM Admin',
            'dial_a', 'pm_support', 'dial_lead' => 'Dial-A',
            default => 'Dealer',
        };
    }

    public function getInitialsAttribute(): string
    {
        return collect(explode(' ', trim($this->name)))
            ->filter()
            ->take(2)
            ->map(fn (string $part) => mb_strtoupper(mb_substr($part, 0, 1)))
            ->implode('');
    }
}
