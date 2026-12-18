<?php

namespace App\Modules\Elections\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ElectionScheduleVerification extends Model
{
    protected $table = 'election_schedule_verifications';

    protected $guarded = [];

    protected $casts = [
        'scope_lga_ids' => 'array',
        'scope_ward_ids' => 'array',
        'verified_at' => 'datetime',
    ];

    public function verifier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by');
    }

    public function schedule(): BelongsTo
    {
        return $this->belongsTo(ElectionSchedule::class, 'election_schedule_id');
    }

    public function constituencies()
    {
        return $this->belongsToMany(
            \App\Modules\ReferenceData\Models\Constituency::class,
            'election_schedule_verification_constituencies'
        )->withTimestamps();
    }
}
