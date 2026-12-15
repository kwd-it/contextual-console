<?php

namespace App\Core\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One evaluation of a finding's check in one inspection run: fail, pass or inconclusive, with the
 * values compared and any lifecycle transition it caused.
 */
class WebsiteFindingObservation extends Model
{
    protected $fillable = [
        'website_finding_id',
        'website_inspection_run_id',
        'website_page_capture_id',
        'outcome',
        'kind',
        'severity',
        'reason',
        'expected_value',
        'expected_origin',
        'observed_value',
        'observed_origin',
        'transition',
        'observed_at',
    ];

    protected $casts = [
        'observed_at' => 'datetime',
    ];

    /**
     * @return BelongsTo<WebsiteFinding, $this>
     */
    public function finding(): BelongsTo
    {
        return $this->belongsTo(WebsiteFinding::class, 'website_finding_id');
    }

    /**
     * @return BelongsTo<WebsiteInspectionRun, $this>
     */
    public function run(): BelongsTo
    {
        return $this->belongsTo(WebsiteInspectionRun::class, 'website_inspection_run_id');
    }

    /**
     * @return BelongsTo<WebsitePageCapture, $this>
     */
    public function capture(): BelongsTo
    {
        return $this->belongsTo(WebsitePageCapture::class, 'website_page_capture_id');
    }
}
