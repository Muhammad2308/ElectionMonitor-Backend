<?php

namespace App\Modules\Elections\Models;

use Illuminate\Database\Eloquent\Model;

class Election extends Model
{
    protected $guarded = [];

    public function constituencies()
    {
        return $this->hasMany(\App\Modules\ReferenceData\Models\Constituency::class);
    }
}
