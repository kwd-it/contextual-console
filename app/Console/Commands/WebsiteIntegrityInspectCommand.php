<?php

namespace App\Console\Commands;

use App\Core\Models\MonitoredSource;
use App\Core\Models\WebsiteInspectionRun;
use App\Core\Models\WebsiteMonitor;
use App\Core\Services\WebsiteIntegrity\WebsiteEvidenceRetention;
use App\Core\Services\WebsiteIntegrity\WebsiteInspectionService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

/**
 * Inspects monitored website pages in a headless browser. One inspection runs at a time across the
 * installation; sources are inspected one after another so a failure stays with its source.
 */
class WebsiteIntegrityInspectCommand extends Command
{
    protected $signature = 'contextual-console:website-integrity:inspect
        {source? : Monitored source key (omit with --all)}
        {--all : Inspect every enabled website monitor}
        {--scheduled : Scheduled run: every enabled monitor, then prune old evidence}
        {--page=* : Only these page keys (single source only)}
        {--no-recheck : Do not re-render pages to verify changes in this run}
        {--force : Inspect a single source even when its monitor is disabled}';

    protected $description = 'Render monitored website pages and check them against the configured expectations.';

    public function handle(WebsiteInspectionService $service, WebsiteEvidenceRetention $retention): int
    {
        if (! config('website_integrity.enabled')) {
            $this->warn('Website integrity monitoring is switched off (WEBSITE_INTEGRITY_ENABLED=false). Nothing was inspected.');

            return $this->option('scheduled') ? self::SUCCESS : self::FAILURE;
        }

        $sourceKey = $this->argument('source');
        $all = $this->option('all') || $this->option('scheduled');

        if (($sourceKey === null) === ! $all) {
            $this->error('Give a source key, or use --all.');

            return self::FAILURE;
        }

        if ($all && $this->option('page') !== []) {
            $this->error('--page can only be used with a single source.');

            return self::FAILURE;
        }

        $monitors = $this->monitors(is_string($sourceKey) ? $sourceKey : null);
        if ($monitors === null) {
            return self::FAILURE;
        }

        if ($monitors === []) {
            $this->line('No enabled website monitors.');

            return self::SUCCESS;
        }

        // The lease covers the worst case for every monitor in this command: two browser batches (each
        // stopped at max_batch_seconds), the longest allowed recheck delay and a margin for evaluation.
        $perMonitor = 2 * max(60, (int) config('website_integrity.browser.max_batch_seconds', 900)) + 900 + 300;
        $lockSeconds = count($monitors) * $perMonitor + 600;
        $lock = Cache::lock(WebsiteInspectionService::LOCK_KEY, $lockSeconds);

        if (! $lock->get()) {
            $this->error('Another website inspection is running. Try again when it has finished.');

            return self::FAILURE;
        }

        $anyFailed = false;

        try {
            $service->abandonStaleRuns();

            foreach ($monitors as $monitor) {
                $run = $service->inspect($monitor, [
                    'trigger' => $this->option('scheduled') ? WebsiteInspectionService::TRIGGER_SCHEDULED : WebsiteInspectionService::TRIGGER_MANUAL,
                    'recheck' => ! $this->option('no-recheck'),
                    'pages' => $all ? null : array_values(array_filter((array) $this->option('page'), 'is_string')),
                ]);

                $anyFailed = $anyFailed || $run->status === WebsiteInspectionRun::STATUS_FAILED;
                $line = sprintf(
                    'source=%s run_id=%d status=%s mode=%s pages=%d/%d checks: passed=%d failed=%d inconclusive=%d',
                    (string) $monitor->monitoredSource->key,
                    (int) $run->id,
                    (string) $run->status,
                    (string) $run->mode,
                    (int) $run->pages_inspected,
                    (int) $run->pages_planned,
                    (int) $run->checks_passed,
                    (int) $run->checks_failed,
                    (int) $run->checks_inconclusive,
                );
                $run->status === WebsiteInspectionRun::STATUS_FAILED ? $this->error($line) : $this->line($line);
                if ($run->error_message) {
                    $this->line('- '.$run->error_message);
                }
            }

            if ($this->option('scheduled')) {
                $pruned = $retention->prune(now());
                $this->line(sprintf('Evidence retention: removed %d capture(s) and %d observation(s).', $pruned['captures'], $pruned['observations']));
            }
        } finally {
            $lock->release();
        }

        return $anyFailed ? self::FAILURE : self::SUCCESS;
    }

    /**
     * @return list<WebsiteMonitor>|null
     */
    private function monitors(?string $sourceKey): ?array
    {
        if ($sourceKey === null) {
            return WebsiteMonitor::query()
                ->with('monitoredSource')
                ->where('enabled', true)
                ->orderBy('monitored_source_id')
                ->get()
                ->all();
        }

        $source = MonitoredSource::query()->where('key', $sourceKey)->first();
        $monitor = $source?->websiteMonitor;

        if ($monitor === null) {
            $this->error('That source has no website integrity configuration.');

            return null;
        }

        if (! $monitor->enabled && ! $this->option('force')) {
            $this->error('Website monitoring is disabled for that source. Use --force to inspect it once anyway.');

            return null;
        }

        $monitor->setRelation('monitoredSource', $source);

        return [$monitor];
    }
}
