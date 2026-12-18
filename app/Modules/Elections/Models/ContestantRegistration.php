<?php

namespace App\Modules\Elections\Models;

use App\Models\User;
use App\Modules\ReferenceData\Models\Constituency;
use Illuminate\Database\Eloquent\Model;

class ContestantRegistration extends Model
{
    protected $table = 'contestant_registrations';

    protected $guarded = [];

    protected $casts = [
        'payment_confirmed_at' => 'datetime',
    ];

    public function constituency()
    {
        return $this->belongsTo(Constituency::class);
    }

    public function schedule()
    {
        return $this->belongsTo(ElectionSchedule::class, 'election_schedule_id');
    }

    public function observers()
    {
        return $this->hasMany(User::class, 'contestant_registration_id');
    }
}
