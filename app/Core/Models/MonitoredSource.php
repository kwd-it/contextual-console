<?php

namespace App\Core\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class MonitoredSource extends Model
{
    protected $fillable = [
        'key',
        'name',
        'display_name',
        'endpoint_url',
        'auth_header_name',
        'auth_token_env_key',
        'http_json_items_key',
        'http_plot_payload_adapter',
        'http_pagination_mode',
        'http_page_param',
        'http_per_page_param',
        'http_per_page',
        'http_max_pages',
    ];

    /**
     * @return HasMany<DatasetSnapshot, $this>
     */
    public function datasetSnapshots(): HasMany
    {
        return $this->hasMany(DatasetSnapshot::class, 'source_id');
    }

    /**
     * @return HasMany<DatasetComparisonRun, $this>
     */
    public function datasetComparisonRuns(): HasMany
    {
        return $this->hasMany(DatasetComparisonRun::class, 'source_id');
    }

    /**
     * Alias for {@see self::datasetComparisonRuns()} used by nested route model binding (`{run}`).
     *
     * @return HasMany<DatasetComparisonRun, $this>
     */
    public function runs(): HasMany
    {
        return $this->hasMany(DatasetComparisonRun::class, 'source_id');
    }

    /**
     * Website integrity monitoring for this source, when an operator has configured it.
     *
     * @return HasOne<WebsiteMonitor, $this>
     */
    public function websiteMonitor(): HasOne
    {
        return $this->hasOne(WebsiteMonitor::class, 'monitored_source_id');
    }

    /**
     * User-facing label for UI; falls back to {@see self::$name} when unset.
     */
    protected function displayLabel(): Attribute
    {
        return Attribute::get(function (): string {
            $displayName = trim((string) ($this->display_name ?? ''));

            if ($displayName !== '') {
                return $displayName;
            }

            return (string) ($this->name ?? '');
        });
    }
}
