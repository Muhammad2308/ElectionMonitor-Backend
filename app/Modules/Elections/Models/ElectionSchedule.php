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
}
