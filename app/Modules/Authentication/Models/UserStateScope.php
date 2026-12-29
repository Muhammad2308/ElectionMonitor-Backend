<?php

namespace App\Modules\Authentication\Models;

use App\Models\User;
use App\Modules\ReferenceData\Models\State;
use Illuminate\Database\Eloquent\Model;

/**
 * A single state grant for a user (state master admin). See the
 * `user_state_scopes` migration for the rationale.
 */
class UserStateScope extends Model
{
    protected $fillable = [
        'user_id',
        'state_id',
        'tenant_id',
        'is_default',
    ];

    protected $casts = [
        'is_default' => 'boolean',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function state()
    {
        return $this->belongsTo(State::class);
    }
}
