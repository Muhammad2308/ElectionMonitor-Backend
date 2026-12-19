<?php

namespace App\Modules\Results\Models;

use App\Modules\ReferenceData\Models\Party;
use Illuminate\Database\Eloquent\Model;

class ElectionResultPartyVote extends Model
{
    protected $fillable = [
        'tenant_id',
        'election_result_id',
        'party_id',
        'votes',
    ];

    protected $casts = [
        'votes' => 'integer',
    ];

    public function party()
    {
        return $this->belongsTo(Party::class);
    }

    public function result()
    {
        return $this->belongsTo(ElectionResult::class, 'election_result_id');
    }
}
