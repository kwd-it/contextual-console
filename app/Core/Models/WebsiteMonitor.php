<?php

namespace App\Core\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Opt-in website integrity monitoring for one monitored source. The JSON configuration is private
 * operator data (stored in the database, never in the repository); see docs/WEBSITE-INTEGRITY.md.
 */
class WebsiteMonitor extends Model
{
    public const MODE_OBSERVE = 'observe';

    public const MODE_REPORT = 'report';

    /** @var list<string> */
    public const MODES = [self::MODE_OBSERVE, self::MODE_REPORT];

    protected $fillable = [
        'monitored_source_id',
        'enabled',
        'mode',
        'config',
        'config_hash',
    ];

    protected $casts = [
        'enabled' => 'boolean',
        'config' => 'array',
    ];

    /**
     * @return BelongsTo<MonitoredSource, $this>
     */
    public function monitoredSource(): BelongsTo
    {
        return $this->belongsTo(MonitoredSource::class, 'monitored_source_id');
    }

    public function reportsToSubscribers(): bool
    {
        return $this->enabled && $this->mode === self::MODE_REPORT;
    }
}
