<?php

namespace App\Modules\Elections\Models;

use App\Modules\ReferenceData\Models\Party;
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

    /**
     * Parties contesting this schedule (the ballot). Empty means the ballot has
     * not been curated yet, in which case capture falls back to all active parties.
     */
    public function parties()
    {
        return $this->belongsToMany(
            Party::class,
            'election_schedule_parties',
            'election_schedule_id',
            'party_id',
        )->orderBy('parties.short_code');
    }
}
