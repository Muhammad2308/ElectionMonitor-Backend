<?php

namespace App\Modules\Elections\Models;

use Illuminate\Database\Eloquent\Model;

class ElectionSchedule extends Model
{
    protected $table = 'election_schedules';

    protected $casts = [
        'starts_at' => 'datetime',
        'ends_at' => 'datetime',
        'accreditation_starts_at' => 'datetime',
    ];

    public function election()
    {
        return $this->belongsTo(Election::class);
    }

    public function verifications()
    {
        return $this->hasMany(ElectionScheduleVerification::class, 'election_schedule_id');
    }

    public function contestantRegistrations()
    {
        return $this->hasMany(ContestantRegistration::class, 'election_schedule_id');
    }
}
