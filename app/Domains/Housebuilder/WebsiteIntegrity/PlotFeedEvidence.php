<?php

namespace App\Domains\Housebuilder\WebsiteIntegrity;

use App\Core\Models\DatasetComparisonRun;
use App\Core\Models\DatasetSnapshot;
use App\Core\Models\MonitoredSource;
use App\Core\Models\WebsiteInspectionRun;
use App\Core\Services\WebsiteIntegrity\ValueParser;
use App\Support\PlotDevelopmentLabel;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * The source's latest plot snapshot (WordPress plot data from the Housebuilder Pack feed) as
 * independent evidence for development starting prices. It is trusted only when it is recent, the
 * latest ingest succeeded and it cannot have been cut short by pagination limits. It is never
 * described as CRM data: it is what WordPress published.
 */
final class PlotFeedEvidence
{
    public const REASON_UNAVAILABLE = 'feed_unavailable';

    public const REASON_STALE = 'feed_stale';

    public const REASON_INGEST_FAILED = 'feed_ingest_failed';

    public const REASON_TRUNCATED = 'feed_truncated';

    public const REASON_MAPPING_MISSING = 'feed_mapping_missing';

    public const REASON_MAPPING_EMPTY = 'feed_mapping_empty';

    public const REASON_DUPLICATE_IDS = 'feed_duplicate_ids';

    public const REASON_PRICES_MISSING = 'feed_prices_missing';

    public const REASON_STATUS_UNRECOGNISED = 'feed_status_unrecognised';

    /**
     * @param  list<array<string, mixed>>  $plots
     */
    private function __construct(
        public readonly string $status,
        public readonly ?string $reason,
        public readonly ?int $snapshotId,
        public readonly ?CarbonInterface $capturedAt,
        private readonly array $plots,
        public readonly string $detail,
    ) {}

    public static function load(MonitoredSource $source, DevelopmentMonitorConfig $config, CarbonInterface $now): self
    {
        if (! $config->calculates()) {
            return new self(WebsiteInspectionRun::FEED_NOT_USED, null, null, null, [], 'Starting prices are not calculated from plot data for this site.');
        }

        $snapshot = DatasetSnapshot::query()
            ->where('source_id', $source->id)
            ->latest('id')
            ->first();

        if ($snapshot === null) {
            return new self(WebsiteInspectionRun::FEED_UNAVAILABLE, self::REASON_UNAVAILABLE, null, null, [], 'No plot snapshot has been captured for this source.');
        }

        $capturedAt = $snapshot->captured_at ?? $snapshot->created_at;
        $payload = is_array($snapshot->payload) ? array_values(array_filter($snapshot->payload, 'is_array')) : [];

        $latestRun = DatasetComparisonRun::query()
            ->where('source_id', $source->id)
            ->latest('id')
            ->first();

        if ($latestRun !== null && $latestRun->status === 'failed' && (int) ($latestRun->previous_snapshot_id ?? 0) >= (int) $snapshot->id) {
            return new self(WebsiteInspectionRun::FEED_STALE, self::REASON_INGEST_FAILED, (int) $snapshot->id, $capturedAt, $payload, 'The latest plot ingest failed, so the last snapshot may be out of date.');
        }

        if ($capturedAt === null || $capturedAt->lt($now->copy()->subHours($config->maxFeedAgeHours))) {
            return new self(WebsiteInspectionRun::FEED_STALE, self::REASON_STALE, (int) $snapshot->id, $capturedAt, $payload, sprintf(
                'The latest plot snapshot is older than %d hour(s).',
                $config->maxFeedAgeHours,
            ));
        }

        if (self::possiblyTruncated($source, count($payload), $config->feedPageCap)) {
            return new self(WebsiteInspectionRun::FEED_TRUNCATED, self::REASON_TRUNCATED, (int) $snapshot->id, $capturedAt, $payload, 'The plot snapshot reached the pagination limit and may be incomplete.');
        }

        return new self(WebsiteInspectionRun::FEED_FRESH, null, (int) $snapshot->id, $capturedAt, $payload, 'Plot snapshot is recent and complete.');
    }

    /**
     * The fetcher stops at http_max_pages, and the Pack caps a page at feed_page_cap rows. A
     * snapshot that filled every page it could fetch may have been cut short.
     */
    public static function possiblyTruncated(MonitoredSource $source, int $rowCount, int $pageCap): bool
    {
        if ($rowCount === 0) {
            return false;
        }

        if (trim((string) ($source->http_pagination_mode ?? '')) === '') {
            return $rowCount >= $pageCap;
        }

        $perPage = (int) ($source->http_per_page ?? 100);
        $perPage = $perPage > 0 ? $perPage : 100;
        $maxPages = (int) ($source->http_max_pages ?? 20);
        $maxPages = $maxPages > 0 ? $maxPages : 20;
        $effective = min($perPage, $pageCap);

        // Asking for more than the server returns makes the first full page look like the last.
        if ($perPage > $pageCap && $rowCount % $pageCap === 0) {
            return true;
        }

        return $rowCount >= $effective * $maxPages;
    }

    public function usable(): bool
    {
        return $this->status === WebsiteInspectionRun::FEED_FRESH;
    }

    /**
     * Starting price for one development from published plots whose status is eligible.
     *
     * @param  array{feed_labels: list<string>, feed_url_prefixes: list<string>}  $development
     * @return array{outcome: string, pence: int|null, reason: string|null, plots: int, eligible: int, recent_change: bool, lowest_plot_ids: list<string>}
     *                                                                                                                                                 outcome: price | no_eligible_plots | uncertain
     */
    public function startingPrice(array $development, DevelopmentMonitorConfig $config, CarbonInterface $now): array
    {
        $result = fn (string $outcome, ?int $pence, ?string $reason, int $plots = 0, int $eligible = 0, bool $recent = false, array $ids = []) => [
            'outcome' => $outcome,
            'pence' => $pence,
            'reason' => $reason,
            'plots' => $plots,
            'eligible' => $eligible,
            'recent_change' => $recent,
            'lowest_plot_ids' => $ids,
        ];

        if (! $this->usable()) {
            return $result('uncertain', null, $this->reason ?? self::REASON_UNAVAILABLE);
        }

        $labels = array_map(fn (string $l) => self::normaliseLabel($l), $development['feed_labels']);
        $prefixes = $development['feed_url_prefixes'];
        if ($labels === [] && $prefixes === []) {
            return $result('uncertain', null, self::REASON_MAPPING_MISSING);
        }

        $mapped = [];
        foreach ($this->plots as $plot) {
            $label = self::normaliseLabel(PlotDevelopmentLabel::fromPlot($plot));
            $byPrefix = is_string($plot['url'] ?? null) && array_filter($prefixes, fn (string $p) => self::urlHasPrefix($plot['url'], $p)) !== [];
            if (in_array($label, $labels, true) || $byPrefix) {
                $mapped[] = $plot;
            }
        }

        if ($mapped === []) {
            return $result('uncertain', null, self::REASON_MAPPING_EMPTY);
        }

        $byId = [];
        foreach ($mapped as $plot) {
            $id = trim((string) ($plot['id'] ?? ''));
            if ($id === '') {
                continue;
            }
            $signature = [strtolower(trim((string) ($plot['status'] ?? ''))), $plot['price'] ?? null];
            if (isset($byId[$id]) && $byId[$id]['signature'] !== $signature) {
                return $result('uncertain', null, self::REASON_DUPLICATE_IDS, count($mapped));
            }
            $byId[$id] = ['plot' => $plot, 'signature' => $signature];
        }
        $plots = array_column($byId, 'plot');

        $graceStart = $now->copy()->subMinutes($config->publishingGraceMinutes);
        $recent = false;
        $eligible = [];
        foreach ($plots as $plot) {
            $status = strtolower(trim((string) ($plot['status'] ?? '')));
            $updated = self::timestamp($plot['last_updated'] ?? null);
            if ($updated !== null && $updated->gte($graceStart)) {
                $recent = true;
            }

            if (in_array($status, $config->eligibleStatuses, true)) {
                $eligible[] = $plot;
            } elseif (! in_array($status, $config->excludedStatuses, true)) {
                return $result('uncertain', null, self::REASON_STATUS_UNRECOGNISED, count($plots), 0, $recent);
            }
        }

        if ($eligible === []) {
            return $result('no_eligible_plots', null, null, count($plots), 0, $recent);
        }

        $prices = [];
        foreach ($eligible as $plot) {
            $money = ValueParser::money($plot['price'] ?? null);
            if ($money === null || $money['pence'] <= 0) {
                if ($config->missingPricePolicy === 'uncertain') {
                    return $result('uncertain', null, self::REASON_PRICES_MISSING, count($plots), count($eligible), $recent);
                }

                continue;
            }
            $prices[(string) $plot['id']] = $money['pence'];
        }

        if ($prices === []) {
            return $result('uncertain', null, self::REASON_PRICES_MISSING, count($plots), count($eligible), $recent);
        }

        $min = min($prices);
        $ids = array_slice(array_keys(array_filter($prices, fn (int $p) => $p === $min)), 0, 5);

        return $result('price', $min, null, count($plots), count($eligible), $recent, array_map('strval', $ids));
    }

    private static function normaliseLabel(string $label): string
    {
        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', html_entity_decode($label, ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?? $label), 'UTF-8');
    }

    private static function timestamp(mixed $value): ?CarbonInterface
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return Carbon::parse($value);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * A prefix is either a path ("/developments/meadow-view/") or an absolute URL, in which case the
     * host must match as well.
     */
    private static function urlHasPrefix(string $url, string $prefix): bool
    {
        $plot = parse_url(trim($url));
        $wanted = parse_url(trim($prefix));
        if ($plot === false || $wanted === false) {
            return false;
        }

        $path = (string) ($plot['path'] ?? '/');
        $prefixPath = (string) ($wanted['path'] ?? '/');
        if ($prefixPath === '' || $path === '') {
            return false;
        }

        if (isset($wanted['host'])) {
            if (strtolower((string) ($plot['host'] ?? '')) !== strtolower((string) $wanted['host'])) {
                return false;
            }
        }

        return str_starts_with($path, $prefixPath);
    }
}
