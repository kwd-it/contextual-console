<?php

namespace App\Core\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Proportionate evidence from rendering one page: structured data blocks with their origin
 * (server-delivered, injected or modified by scripts), the visible text the checks read, redirects,
 * refused requests and hashes of the original and rendered documents. Full HTML is not stored.
 */
class WebsitePageCapture extends Model
{
    public const OUTCOME_OK = 'ok';

    public const OUTCOME_FAILED = 'failed';

    protected $fillable = [
        'website_inspection_run_id',
        'monitored_source_id',
        'page_key',
        'attempt',
        'url',
        'final_url',
        'outcome',
        'failure_type',
        'failure_message',
        'http_status',
        'settled',
        'jsonld_server_count',
        'jsonld_rendered_count',
        'jsonld_injected_count',
        'jsonld_modified_count',
        'jsonld_invalid_count',
        'evidence',
        'captured_at',
    ];

    protected $casts = [
        'settled' => 'boolean',
        'evidence' => 'array',
        'captured_at' => 'datetime',
    ];

    /**
     * @return BelongsTo<WebsiteInspectionRun, $this>
     */
    public function run(): BelongsTo
    {
        return $this->belongsTo(WebsiteInspectionRun::class, 'website_inspection_run_id');
    }

    /**
     * @return BelongsTo<MonitoredSource, $this>
     */
    public function monitoredSource(): BelongsTo
    {
        return $this->belongsTo(MonitoredSource::class, 'monitored_source_id');
    }
}
