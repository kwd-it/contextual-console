<?php

namespace App\Core\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class WebsiteInspectionRun extends Model
{
    public const STATUS_RUNNING = 'running';

    /** Every planned page was rendered and evaluated. */
    public const STATUS_COMPLETED = 'completed';

    /** Some pages could not be inspected; findings for those pages were left unchanged. */
    public const STATUS_PARTIAL = 'partial';

    /** Nothing could be inspected (runtime, configuration or every page failed). */
    public const STATUS_FAILED = 'failed';

    /** A run still marked running after this many minutes is treated as abandoned. */
    public const ABANDONED_AFTER_MINUTES = 60;

    /** Every configured page was planned: the run counts as monitoring coverage for the source. */
    public const SCOPE_FULL = 'full';

    /**
     * Only some pages were planned (--page). The run still updates the findings it evaluates, but it
     * is never read as the source's coverage, so it cannot hide a failed, overdue or incomplete
     * full inspection.
     */
    public const SCOPE_TARGETED = 'targeted';

    public const FEED_FRESH = 'fresh';

    public const FEED_STALE = 'stale';

    public const FEED_TRUNCATED = 'truncated';

    public const FEED_UNAVAILABLE = 'unavailable';

    public const FEED_NOT_USED = 'not_used';

    protected $fillable = [
        'monitored_source_id',
        'trigger',
        'scope',
        'mode',
        'status',
        'started_at',
        'finished_at',
        'pages_planned',
        'pages_inspected',
        'pages_failed',
        'checks_passed',
        'checks_failed',
        'checks_inconclusive',
        'plot_snapshot_id',
        'feed_status',
        'summary',
        'error_message',
        'config_hash',
    ];

    protected $casts = [
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
        'summary' => 'array',
    ];

    /**
     * @return BelongsTo<MonitoredSource, $this>
     */
    public function monitoredSource(): BelongsTo
    {
        return $this->belongsTo(MonitoredSource::class, 'monitored_source_id');
    }

    /**
     * @return HasMany<WebsitePageCapture, $this>
     */
    public function captures(): HasMany
    {
        return $this->hasMany(WebsitePageCapture::class, 'website_inspection_run_id');
    }

    /**
     * @return HasMany<WebsiteFindingObservation, $this>
     */
    public function observations(): HasMany
    {
        return $this->hasMany(WebsiteFindingObservation::class, 'website_inspection_run_id');
    }

    /**
     * Runs that planned every configured page.
     *
     * @param  Builder<WebsiteInspectionRun>  $query
     * @return Builder<WebsiteInspectionRun>
     */
    public function scopeFullCoverage(Builder $query): Builder
    {
        return $query->where('scope', self::SCOPE_FULL);
    }

    public function isTargeted(): bool
    {
        return $this->scope === self::SCOPE_TARGETED;
    }

    /**
     * The run did not finish: either it is still running or it was abandoned (process killed).
     */
    public function isUnfinished(): bool
    {
        return $this->status === self::STATUS_RUNNING;
    }

    public function isAbandoned(): bool
    {
        return $this->status === self::STATUS_RUNNING
            && $this->started_at !== null
            && $this->started_at->lt(now()->subMinutes(self::ABANDONED_AFTER_MINUTES));
    }
}
