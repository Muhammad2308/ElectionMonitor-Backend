<?php

namespace App\Modules\Results\Models;

use Illuminate\Database\Eloquent\Model;

class ElectionResultPhoto extends Model
{
    protected $fillable = [
        'tenant_id',
        'result_id',
        'storage_path',
        'mime_type',
        'size_bytes',
        'sha256',
    ];

    public function result()
    {
        return $this->belongsTo(ElectionResult::class, 'result_id');
    }
}
