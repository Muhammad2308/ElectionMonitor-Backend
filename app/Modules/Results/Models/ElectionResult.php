<?php

namespace App\Modules\Results\Models;

use App\Models\User;
use App\Modules\Assignments\Models\ObserverAssignment;
use App\Modules\Elections\Models\ElectionSchedule;
use App\Modules\ReferenceData\Models\PollingUnit;
use Illuminate\Database\Eloquent\Model;

class ElectionResult extends Model
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_VERIFIED = 'verified';
    public const STATUS_REJECTED = 'rejected';

    protected $fillable = [
        'uuid',
        'tenant_id',
        'submitted_by',
        'polling_unit_id',
        'assignment_id',
        'election_schedule_id',
        'latitude',
        'longitude',
        'accuracy_m',
        'captured_at',
        'status',
        'accredited_voters',
        'total_valid_votes',
        'rejected_ballots',
        'total_votes_cast',
        'reviewed_by',
        'reviewed_at',
        'review_note',
    ];

    protected $casts = [
        'latitude'           => 'float',
        'longitude'          => 'float',
        'accuracy_m'         => 'float',
        'captured_at'        => 'datetime',
        'reviewed_at'        => 'datetime',
        'accredited_voters'  => 'integer',
        'total_valid_votes'  => 'integer',
        'rejected_ballots'   => 'integer',
        'total_votes_cast'   => 'integer',
    ];

    public function submitter()
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    public function reviewer()
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function pollingUnit()
    {
        return $this->belongsTo(PollingUnit::class);
    }

    public function assignment()
    {
        return $this->belongsTo(ObserverAssignment::class, 'assignment_id');
    }

    public function electionSchedule()
    {
        return $this->belongsTo(ElectionSchedule::class, 'election_schedule_id');
    }

    public function photos()
    {
        return $this->hasMany(ElectionResultPhoto::class, 'result_id')->orderBy('id');
    }

    public function partyVotes()
    {
        return $this->hasMany(ElectionResultPartyVote::class, 'election_result_id')->orderBy('party_id');
    }
}
