<?php

namespace App\Modules\ReferenceData\Models;

use Illuminate\Database\Eloquent\Model;

class Constituency extends Model
{
    protected $fillable = ['state_id', 'election_id', 'code', 'name', 'is_active'];

    protected $casts = ['is_active' => 'boolean'];

    public function state()
    {
        return $this->belongsTo(State::class);
    }

    public function election()
    {
        return $this->belongsTo(\App\Modules\Elections\Models\Election::class);
    }

    public function lgas()
    {
        return $this->belongsToMany(Lga::class, 'constituency_lgas')
            ->withPivot('coverage')->withTimestamps();
    }

    public function wards()
    {
        return $this->belongsToMany(Ward::class, 'constituency_wards')->withTimestamps();
    }

    public function contestantRegistrations()
    {
        return $this->hasMany(\App\Modules\Elections\Models\ContestantRegistration::class);
    }
}
