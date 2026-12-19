<?php

namespace App\Modules\ReferenceData\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Canonical political party reference (ADC, APC, PDP, NDC, ...).
 *
 * Platform-level: no tenant_id. A fuller party record with logos and lifecycle
 * metadata is a later enhancement.
 */
class Party extends Model
{
    protected $fillable = [
        'name',
        'short_code',
        'is_active',
    ];

    protected $casts = [
        'is_active' => 'boolean',
    ];
}
