<?php

namespace App\Core\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A durable website integrity discrepancy, identified by source, entity, rule and field. Repeated
 * observations of the same discrepancy update this row instead of creating new ones.
 *
 * System state (set by observations): unverified -> active -> recovering -> resolved, with
 * unverified -> transient when a first sighting does not repeat, and retired when the page or check
 * is no longer configured. Review status (set by people):
 * open, acknowledged or suppressed. Inconclusive observations never change the state.
 */
class WebsiteFinding extends Model
{
    /** Seen, awaiting verification before it is reported as a confirmed problem. */
    public const STATE_UNVERIFIED = 'unverified';

    /** Confirmed and still failing. */
    public const STATE_ACTIVE = 'active';

    /** Confirmed, passed once since; recovery not yet verified. */
    public const STATE_RECOVERING = 'recovering';

    /** Verified recovery. A later failure is a recurrence. */
    public const STATE_RESOLVED = 'resolved';

    /** Seen once, then not confirmed. Never reported as a problem. */
    public const STATE_TRANSIENT = 'transient';

    /** The page or check is no longer configured, so the finding can no longer be evaluated. */
    public const STATE_RETIRED = 'retired';

    /** @var list<string> States that represent a believed-current problem. */
    public const CURRENT_STATES = [self::STATE_UNVERIFIED, self::STATE_ACTIVE, self::STATE_RECOVERING];

    /** @var list<string> Confirmed problems. */
    public const CONFIRMED_STATES = [self::STATE_ACTIVE, self::STATE_RECOVERING];

    /** @var list<string> */
    public const STATES = [
        self::STATE_UNVERIFIED,
        self::STATE_ACTIVE,
        self::STATE_RECOVERING,
        self::STATE_RESOLVED,
        self::STATE_TRANSIENT,
        self::STATE_RETIRED,
    ];

    public const REVIEW_OPEN = 'open';

    public const REVIEW_ACKNOWLEDGED = 'acknowledged';

    /** Hidden from reports until the finding materially changes or recurs. */
    public const REVIEW_SUPPRESSED = 'suppressed';

    /** @var list<string> */
    public const REVIEW_STATUSES = [self::REVIEW_OPEN, self::REVIEW_ACKNOWLEDGED, self::REVIEW_SUPPRESSED];

    public const SEVERITY_ERROR = 'error';

    public const SEVERITY_WARNING = 'warning';

    public const SEVERITY_INFO = 'info';

    protected $fillable = [
        'monitored_source_id',
        'identity',
        'entity_type',
        'entity_key',
        'entity_label',
        'rule',
        'field',
        'kind',
        'severity',
        'state',
        'review_status',
        'review_note',
        'reviewed_by_user_id',
        'reviewed_at',
        'excepted',
        'exception_reason',
        'is_baseline',
        'message',
        'expected_value',
        'expected_origin',
        'observed_value',
        'observed_origin',
        'page_url',
        'context',
        'verification',
        'observation_count',
        'failure_streak',
        'pass_streak',
        'recurrence_count',
        'change_count',
        'first_detected_at',
        'last_detected_at',
        'confirmed_at',
        'materially_changed_at',
        'resolved_at',
        'last_evaluated_at',
        'state_changed_at',
        'first_run_id',
        'last_run_id',
        'last_capture_id',
    ];

    protected $attributes = [
        'review_status' => self::REVIEW_OPEN,
    ];

    protected $casts = [
        'excepted' => 'boolean',
        'is_baseline' => 'boolean',
        'context' => 'array',
        'verification' => 'array',
        'reviewed_at' => 'datetime',
        'first_detected_at' => 'datetime',
        'last_detected_at' => 'datetime',
        'confirmed_at' => 'datetime',
        'materially_changed_at' => 'datetime',
        'resolved_at' => 'datetime',
        'last_evaluated_at' => 'datetime',
        'state_changed_at' => 'datetime',
    ];

    /**
     * Confirmed, open, not excepted: what subscribers are told about.
     *
     * @param  Builder<WebsiteFinding>  $query
     * @return Builder<WebsiteFinding>
     */
    public function scopeReportable(Builder $query): Builder
    {
        return $query
            ->whereIn('state', self::CONFIRMED_STATES)
            ->where('review_status', self::REVIEW_OPEN)
            ->where('excepted', false);
    }

    /**
     * @param  Builder<WebsiteFinding>  $query
     * @return Builder<WebsiteFinding>
     */
    public function scopeCurrent(Builder $query): Builder
    {
        return $query->whereIn('state', self::CURRENT_STATES);
    }

    /**
     * @return BelongsTo<MonitoredSource, $this>
     */
    public function monitoredSource(): BelongsTo
    {
        return $this->belongsTo(MonitoredSource::class, 'monitored_source_id');
    }

    /**
     * @return BelongsTo<WebsiteInspectionRun, $this>
     */
    public function lastRun(): BelongsTo
    {
        return $this->belongsTo(WebsiteInspectionRun::class, 'last_run_id');
    }

    /**
     * @return BelongsTo<WebsitePageCapture, $this>
     */
    public function lastCapture(): BelongsTo
    {
        return $this->belongsTo(WebsitePageCapture::class, 'last_capture_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function reviewedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by_user_id');
    }

    /**
     * @return HasMany<WebsiteFindingObservation, $this>
     */
    public function observations(): HasMany
    {
        return $this->hasMany(WebsiteFindingObservation::class, 'website_finding_id');
    }

    public function isConfirmed(): bool
    {
        return in_array($this->state, self::CONFIRMED_STATES, true);
    }

    public function stateLabel(): string
    {
        return match ($this->state) {
            self::STATE_UNVERIFIED => 'Awaiting verification',
            self::STATE_ACTIVE => 'Active',
            self::STATE_RECOVERING => 'Recovering',
            self::STATE_RESOLVED => 'Resolved',
            self::STATE_TRANSIENT => 'Not confirmed',
            self::STATE_RETIRED => 'No longer monitored',
            default => ucfirst((string) $this->state),
        };
    }
}
