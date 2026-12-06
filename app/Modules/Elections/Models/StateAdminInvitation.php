<?php

namespace App\Modules\Elections\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;

class StateAdminInvitation extends Model
{
    protected $fillable = [
        'user_id',
        'tenant_id',
        'state_id',
        'lga_id',
        'election_schedule_id',
        'invited_by',
        'name',
        'email',
        'token_hash',
        'status',
        'delivery_status',
        'delivery_error',
        'expires_at',
        'accepted_at',
    ];

    protected $casts = [
        'expires_at' => 'datetime',
        'accepted_at' => 'datetime',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
