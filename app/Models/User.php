<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Permission\Traits\HasRoles;
use App\Modules\ReferenceData\Models\State;

class User extends Authenticatable
{
    use HasFactory, Notifiable, HasApiTokens, HasRoles;

    /**
     * Roles that share the field-observer capability set. A party agent, LGA
     * agent, and ward agent are distinct role_types (so they are reportable
     * and user-coded independently) but behave exactly like an observer
     * throughout the platform.
     */
    public const OBSERVER_ROLE_TYPES = ['observer', 'party_agent', 'lga_agent', 'ward_agent'];

    protected $fillable = [
        'name',
        'email',
        'password',
        'state_id',
        'contestant_registration_id',
        'lga_id',
        'device_id',
        'phone',
        'status',
        'last_login_at',
    ];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at'    => 'datetime',
            'last_login_at'        => 'datetime',
            'password'             => 'hashed',
            'must_change_password' => 'boolean',
        ];
    }

    public function state()
    {
        return $this->belongsTo(State::class);
    }

    public function lga()
    {
        return $this->belongsTo(\App\Modules\ReferenceData\Models\Lga::class);
    }

    public function incidents()
    {
        return $this->hasMany(\App\Modules\Incidents\Models\Incident::class, 'reporter_id');
    }

    public function assignments()
    {
        return $this->hasMany(\App\Modules\Assignments\Models\ObserverAssignment::class, 'observer_id');
    }

    public function contestantRegistration()
    {
        return $this->belongsTo(\App\Modules\Elections\Models\ContestantRegistration::class);
    }

    /** LGAs this user is currently authorized to administer. */
    public function adminLgaAssignments()
    {
        return $this->hasMany(\App\Modules\Assignments\Models\AdminLgaAssignment::class, 'user_id');
    }

    public function assignedLgas()
    {
        return $this->belongsToMany(
            \App\Modules\ReferenceData\Models\Lga::class,
            'admin_lga_assignments',
            'user_id',
            'lga_id'
        )->withPivot(['tenant_id', 'assigned_by', 'platform_assigned_by', 'is_active', 'assigned_at'])
            ->wherePivot('is_active', true);
    }

    public function checkIns()
    {
        return $this->hasMany(\App\Modules\Observers\Models\ObserverCheckIn::class, 'observer_id');
    }

    public function gpsLocations()
    {
        return $this->hasMany(\App\Modules\Observers\Models\GpsLocation::class);
    }

    public function activityLogs()
    {
        return $this->hasMany(\App\Modules\Audit\Models\ActivityLog::class);
    }

    public function isSuspended(): bool
    {
        return $this->status === 'suspended';
    }

    /** True when this user is a field observer or an observer-equivalent party agent. */
    public function isObserverLike(): bool
    {
        return in_array($this->role_type, self::OBSERVER_ROLE_TYPES, true);
    }
}
