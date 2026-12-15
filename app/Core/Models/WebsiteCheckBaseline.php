<?php

namespace App\Core\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Records that a check (source, entity, rule and field) has been evaluated conclusively at least
 * once. Only a pass or a failure from complete evidence counts; inconclusive results never
 * establish a baseline. A finding first detected on that first evaluation was already present when
 * the check started; a finding detected after it is new.
 */
class WebsiteCheckBaseline extends Model
{
    protected $fillable = [
        'monitored_source_id',
        'identity',
        'entity_key',
        'first_outcome',
        'first_run_id',
        'established_at',
    ];

    protected $casts = [
        'established_at' => 'datetime',
    ];
}
