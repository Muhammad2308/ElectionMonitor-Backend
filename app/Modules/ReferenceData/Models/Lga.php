<?php

namespace App\Modules\ReferenceData\Models;

use Illuminate\Database\Eloquent\Model;

class Lga extends Model
{
    protected $fillable = ['state_id', 'name'];

    public function state()
    {
        return $this->belongsTo(State::class);
    }

    public function wards()
    {
        return $this->hasMany(Ward::class);
    }

    public function adminAssignments()
    {
        return $this->hasMany(\App\Modules\Assignments\Models\AdminLgaAssignment::class);
    }

    public function constituencies()
    {
        return $this->belongsToMany(Constituency::class, 'constituency_lgas')
            ->withPivot('coverage')->withTimestamps();
    }
}
