<?php

namespace App\Support;

use App\Core\Models\DatasetComparisonRun;
use App\Core\Models\DatasetIssue;
use App\Core\Models\MonitoredSource;
use App\Core\Services\SourceRunFailedIssueService;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class DailyMonitoringSummaryBuilder
{
    /** Example issues shown per error or warning group. */
    private const EXAMPLES_PER_GROUP = 3;

    private const FAILURE_REASON_MAX_LENGTH = 240;

    /** @var list<string> */
    private const SUCCESSFUL_RUN_STATUSES = ['completed', 'baseline'];

    public function __construct(
        private readonly WebsiteIntegrityDigestSections $websiteSections = new WebsiteIntegrityDigestSections,
    ) {}

    public function build(int $hours): string
    {
        return $this->buildReport($hours)->toPlainText();
    }

    public function buildReport(int $hours): DailyMonitoringSummaryReport
    {
        if ($hours <= 0) {
            throw new \InvalidArgumentException('--hours must be a positive integer.');
        }

        $cutoff = now()->subHours($hours);

        $periodLatestRunIdsBySourceId = $this->periodLatestRunIdsBySourceId($cutoff);

        $periodLatestRunIds = array_values(array_unique(array_filter(
            $periodLatestRunIdsBySourceId->values()->all(),
            fn ($id) => $id !== null
        )));

        // Sources the scheduler runs (same rule as contextual-console:run-scheduled-sources).
        // One without a run in the period is reported so missing coverage cannot read as all clear.
        $sourcesWithoutPeriodRun = MonitoredSource::query()
            ->whereNotNull('endpoint_url')
            ->where('endpoint_url', '!=', '')
            ->whereNotIn('id', $periodLatestRunIdsBySourceId->keys()->all())
            ->orderBy('id')
            ->get();

        $links = $this->reportLinks();

        // Website integrity sections (report-mode monitors only; none while the feature is off).
        $websiteSections = $this->websiteSections->build($cutoff, $hours);

        if ($periodLatestRunIds === [] && $sourcesWithoutPeriodRun->isEmpty() && $websiteSections === []) {
            return new DailyMonitoringSummaryReport(...[
                'emptyMessage' => sprintf(
                    'No monitoring runs found in the last %d hour(s) (since %s).',
                    $hours,
                    DisplayTimestamp::format($cutoff),
                ),
                'reportDateLabel' => $this->reportDateLabel(),
                ...$links,
            ]);
        }

        $sourceIds = array_values(array_unique(array_merge(
            $periodLatestRunIdsBySourceId->keys()->map(fn ($id) => (int) $id)->all(),
            $sourcesWithoutPeriodRun->pluck('id')->map(fn ($id) => (int) $id)->all(),
        )));

        $overallLatestRunIdsBySourceId = DatasetComparisonRun::query()
            ->whereIn('source_id', $sourceIds)
            ->select('source_id', DB::raw('max(id) as latest_run_id'))
            ->groupBy('source_id')
            ->pluck('latest_run_id', 'source_id');

        $periodRuns = DatasetComparisonRun::query()
            ->with('source')
            ->whereIn('id', $periodLatestRunIds)
            ->orderBy('source_id')
            ->get();

        $overallLatestRuns = DatasetComparisonRun::query()
            ->whereIn('id', array_values(array_filter($overallLatestRunIdsBySourceId->values()->all())))
            ->get()
            ->keyBy('source_id');

        $activeIssuesBySourceId = $periodLatestRunIds === []
            ? collect()
            : DatasetIssue::query()
                ->active()
                ->whereIn('monitored_source_id', $sourceIds)
                ->whereIn('dataset_comparison_run_id', $periodLatestRunIds)
                ->orderBy('monitored_source_id')
                ->orderBy('id')
                ->get()
                ->groupBy('monitored_source_id');

        // Failed runs in the period, so a failure that a later run recovered from stays visible.
        $periodFailuresBySourceId = DatasetComparisonRun::query()
            ->whereIn('source_id', $sourceIds)
            ->where('status', 'failed')
            ->where(fn ($q) => $this->whereRunInPeriod($q, $cutoff))
            ->select('source_id', DB::raw('count(*) as failed_count'), DB::raw('max(id) as latest_failed_id'))
            ->groupBy('source_id')
            ->get()
            ->keyBy('source_id');

        $failedLatestRunIds = $overallLatestRuns
            ->filter(fn (DatasetComparisonRun $run) => $run->status === 'failed')
            ->pluck('id')
            ->all();

        $failureIssuesByRunId = $failedLatestRunIds === []
            ? collect()
            : DatasetIssue::query()
                ->where('issue_type', SourceRunFailedIssueService::ISSUE_TYPE)
                ->whereIn('dataset_comparison_run_id', $failedLatestRunIds)
                ->orderBy('id')
                ->get()
                ->unique('dataset_comparison_run_id')
                ->keyBy('dataset_comparison_run_id');

        $sections = [];

        foreach ($periodRuns as $periodRun) {
            $source = $periodRun->source;
            if ($source === null) {
                continue;
            }

            $currentRun = $overallLatestRuns->get((int) $source->id) ?? $periodRun;

            $sections[] = $this->runSection(
                source: $source,
                periodRun: $periodRun,
                currentRun: $currentRun,
                activeIssues: $activeIssuesBySourceId->get((int) $source->id, collect()),
                failureIssue: $failureIssuesByRunId->get((int) $currentRun->id),
                periodFailures: $periodFailuresBySourceId->get((int) $source->id),
                cutoff: $cutoff,
            );
        }

        foreach ($sourcesWithoutPeriodRun as $source) {
            $sections[] = $this->sectionWithoutPeriodRun(
                source: $source,
                lastRun: $overallLatestRuns->get((int) $source->id),
                cutoff: $cutoff,
                hours: $hours,
            );
        }

        foreach ($websiteSections as $websiteSection) {
            $sections[] = $websiteSection;
        }

        return new DailyMonitoringSummaryReport(...[
            'emptyMessage' => null,
            'periodLabel' => sprintf(
                'Period: last %d hour(s) (since %s)',
                $hours,
                DisplayTimestamp::format($cutoff),
            ),
            'sources' => $sections,
            'reportDateLabel' => $this->reportDateLabel(),
            ...$links,
        ]);
    }

    /**
     * @return Collection<int, int|null>
     */
    private function periodLatestRunIdsBySourceId(Carbon $cutoff): Collection
    {
        return DatasetComparisonRun::query()
            ->where(fn ($q) => $this->whereRunInPeriod($q, $cutoff))
            ->select('source_id', DB::raw('max(id) as latest_run_id'))
            ->groupBy('source_id')
            ->pluck('latest_run_id', 'source_id');
    }

    /**
     * @param  Builder<DatasetComparisonRun>  $query
     */
    private function whereRunInPeriod($query, CarbonInterface $cutoff): void
    {
        $query->where(function ($q2) use ($cutoff): void {
            $q2->whereNotNull('started_at')
                ->where('started_at', '>=', $cutoff);
        })->orWhere(function ($q2) use ($cutoff): void {
            $q2->whereNull('started_at')
                ->where('created_at', '>=', $cutoff);
        });
    }

    /**
     * @param  Collection<int, DatasetIssue>  $activeIssues  Active issues on the period's latest run.
     */
    private function runSection(
        MonitoredSource $source,
        DatasetComparisonRun $periodRun,
        DatasetComparisonRun $currentRun,
        Collection $activeIssues,
        ?DatasetIssue $failureIssue,
        ?DatasetComparisonRun $periodFailures,
        CarbonInterface $cutoff,
    ): DailyMonitoringSummarySourceSection {
        $added = 0;
        $removed = 0;
        $changed = 0;

        if ($periodRun->status === 'completed' && is_array($periodRun->summary)) {
            $added = (int) ($periodRun->summary['added'] ?? 0);
            $removed = (int) ($periodRun->summary['removed'] ?? 0);
            $changed = (int) ($periodRun->summary['changed'] ?? 0);
        }

        $severityCounts = $activeIssues
            ->groupBy('severity')
            ->map(fn ($group) => $group->count())
            ->all();

        $errorCount = (int) ($severityCounts['error'] ?? 0);
        $warningCount = (int) ($severityCounts['warning'] ?? 0);
        $infoCount = (int) ($severityCounts['info'] ?? 0);

        $currentSucceeded = in_array($currentRun->status, self::SUCCESSFUL_RUN_STATUSES, true);
        // Failed runs in the period that a later successful run has superseded.
        $recoveredFailureCount = $currentSucceeded && $periodFailures !== null
            && (int) $periodFailures->latest_failed_id < (int) $currentRun->id
                ? (int) $periodFailures->failed_count
                : 0;
        $recovered = $recoveredFailureCount > 0;

        $status = match (true) {
            $currentRun->status === 'failed' => DailyMonitoringSummarySourceSection::STATUS_FAILING,
            $errorCount > 0 => DailyMonitoringSummarySourceSection::STATUS_ERRORS,
            ! $currentSucceeded => DailyMonitoringSummarySourceSection::STATUS_INCOMPLETE,
            $warningCount > 0 => DailyMonitoringSummarySourceSection::STATUS_WARNINGS,
            $recovered => DailyMonitoringSummarySourceSection::STATUS_RECOVERED,
            $infoCount > 0 => DailyMonitoringSummarySourceSection::STATUS_INFO,
            $added + $removed + $changed > 0 => DailyMonitoringSummarySourceSection::STATUS_CHANGES,
            default => DailyMonitoringSummarySourceSection::STATUS_HEALTHY,
        };

        $statusDetail = match (true) {
            $status === DailyMonitoringSummarySourceSection::STATUS_FAILING => sprintf(
                'Latest run failed at %s and has not recovered.',
                $this->shortTime($currentRun->finished_at ?? $currentRun->started_at),
            ),
            ! $currentSucceeded => sprintf(
                'Latest run did not finish (status: %s).',
                $currentRun->status !== null && $currentRun->status !== '' ? $currentRun->status : 'unknown',
            ),
            $currentRun->status === 'baseline' => sprintf(
                'Baseline recorded at %s.',
                $this->shortTime($currentRun->finished_at ?? $currentRun->started_at),
            ),
            default => sprintf(
                'Checked at %s.',
                $this->shortTime($currentRun->finished_at ?? $currentRun->started_at),
            ),
        };

        $failureReason = null;
        $failureIssueUrl = null;
        if ($status === DailyMonitoringSummarySourceSection::STATUS_FAILING && $failureIssue !== null) {
            $diagnostics = FailedRunDiagnostics::forRun('failed', [$failureIssue]);
            $failureReason = $diagnostics['exceptionMessage'] ?? null;
            if ($failureReason === null && trim((string) $failureIssue->message) !== '') {
                $failureReason = trim((string) $failureIssue->message);
            }
            $failureReason = $failureReason !== null
                ? Str::limit($this->withoutUrls($failureReason), self::FAILURE_REASON_MAX_LENGTH, '...')
                : null;
            $failureIssueUrl = route('issues.show', $failureIssue, absolute: true);
        }

        $recoveryDetail = $recovered
            ? sprintf(
                '%s in this period, then the latest run %s at %s.',
                $recoveredFailureCount === 1 ? '1 run failed' : $recoveredFailureCount.' runs failed',
                $currentRun->status,
                $this->shortTime($currentRun->finished_at ?? $currentRun->started_at),
            )
            : null;

        if ($status === DailyMonitoringSummarySourceSection::STATUS_RECOVERED) {
            $statusDetail = (string) $recoveryDetail;
        }

        return new DailyMonitoringSummarySourceSection(
            name: $source->display_label,
            sourceKey: (string) $source->key,
            status: $status,
            statusDetail: $statusDetail,
            recoveryDetail: $recoveryDetail,
            sourceShowUrl: route('sources.show', $source, absolute: true),
            runShowUrl: route('sources.runs.show', [$source, $currentRun], absolute: true),
            findingsRunShowUrl: route('sources.runs.show', [$source, $periodRun], absolute: true),
            changesUrl: $this->changesUrl($source, $cutoff),
            failureReason: $failureReason,
            failureIssueUrl: $failureIssueUrl,
            added: $added,
            removed: $removed,
            changed: $changed,
            errorCount: $errorCount,
            warningCount: $warningCount,
            infoCount: $infoCount,
            hasActiveFailureIssue: $activeIssues->contains(
                fn (DatasetIssue $issue) => $issue->issue_type === SourceRunFailedIssueService::ISSUE_TYPE,
            ),
            issueGroups: $this->issueGroups($activeIssues),
        );
    }

    private function sectionWithoutPeriodRun(
        MonitoredSource $source,
        ?DatasetComparisonRun $lastRun,
        CarbonInterface $cutoff,
        int $hours,
    ): DailyMonitoringSummarySourceSection {
        // A source added during the period may simply not have reached its first scheduled run yet.
        $addedDuringPeriod = $lastRun === null
            && $source->created_at !== null
            && $source->created_at->greaterThan($cutoff);

        if ($addedDuringPeriod) {
            return new DailyMonitoringSummarySourceSection(
                name: $source->display_label,
                sourceKey: (string) $source->key,
                status: DailyMonitoringSummarySourceSection::STATUS_AWAITING_FIRST_RUN,
                statusDetail: sprintf('Added at %s; awaiting its first scheduled run.', $this->shortTime($source->created_at)),
                sourceShowUrl: route('sources.show', $source, absolute: true),
            );
        }

        $statusDetail = $lastRun !== null
            ? sprintf(
                'No monitoring run in the last %s. Last run %s at %s.',
                DailyMonitoringSummaryText::plural($hours, 'hour'),
                $lastRun->status,
                $this->shortTime($lastRun->finished_at ?? $lastRun->started_at ?? $lastRun->created_at),
            )
            : sprintf(
                'No monitoring run in the last %s, and no runs recorded.',
                DailyMonitoringSummaryText::plural($hours, 'hour'),
            );

        return new DailyMonitoringSummarySourceSection(
            name: $source->display_label,
            sourceKey: (string) $source->key,
            status: DailyMonitoringSummarySourceSection::STATUS_MISSING,
            statusDetail: $statusDetail,
            sourceShowUrl: route('sources.show', $source, absolute: true),
            runShowUrl: $lastRun !== null
                ? route('sources.runs.show', [$source, $lastRun], absolute: true)
                : null,
        );
    }

    /**
     * Group findings by severity, type and message; the run failure itself is reported separately.
     *
     * @param  Collection<int, DatasetIssue>  $activeIssues
     * @return list<DailyMonitoringSummaryIssueGroup>
     */
    private function issueGroups(Collection $activeIssues): array
    {
        $groups = $activeIssues
            ->reject(fn (DatasetIssue $issue) => $issue->issue_type === SourceRunFailedIssueService::ISSUE_TYPE)
            ->groupBy(fn (DatasetIssue $issue) => implode("\0", [
                (string) $issue->severity,
                (string) $issue->issue_type,
                trim((string) $issue->message),
            ]))
            ->map(function (Collection $issues): DailyMonitoringSummaryIssueGroup {
                /** @var DatasetIssue $first */
                $first = $issues->first();
                $severity = (string) $first->severity;

                // Examples identify affected plots; issues without an entity add nothing beyond the message.
                $examples = in_array($severity, ['error', 'warning'], true)
                    ? $issues
                        ->filter(fn (DatasetIssue $issue) => trim((string) $issue->entity_id) !== '')
                        ->take(self::EXAMPLES_PER_GROUP)
                        ->map(fn (DatasetIssue $issue) => $this->issueLine($issue))
                        ->values()
                        ->all()
                    : [];

                return new DailyMonitoringSummaryIssueGroup(
                    severity: $severity,
                    issueType: $first->issue_type !== null && $first->issue_type !== '' ? (string) $first->issue_type : null,
                    message: trim((string) $first->message),
                    count: $issues->count(),
                    examples: $examples,
                );
            })
            ->values()
            ->all();

        $severityRank = ['error' => 0, 'warning' => 1, 'info' => 2];

        usort($groups, fn (DailyMonitoringSummaryIssueGroup $a, DailyMonitoringSummaryIssueGroup $b) => [
            $severityRank[$a->severity] ?? 3,
            -$a->count,
            $a->message,
            (string) $a->issueType,
        ] <=> [
            $severityRank[$b->severity] ?? 3,
            -$b->count,
            $b->message,
            (string) $b->issueType,
        ]);

        return $groups;
    }

    private function issueLine(DatasetIssue $issue): DailyMonitoringSummaryIssueLine
    {
        $entityId = $issue->entity_id !== null ? trim((string) $issue->entity_id) : '';
        $entityType = trim((string) ($issue->entity_type ?? ''));

        $entityLabel = null;
        if ($entityId !== '') {
            $entityLabel = ($entityType === '' || $entityType === 'plot' ? 'Plot' : Str::ucfirst($entityType)).' '.$entityId;
        }

        return new DailyMonitoringSummaryIssueLine(
            severity: (string) $issue->severity,
            issueType: $issue->issue_type !== null && $issue->issue_type !== '' ? (string) $issue->issue_type : null,
            message: trim((string) $issue->message),
            transition: IssueChangeDetail::transitionLabel($issue),
            entityLabel: $entityLabel,
            issueShowUrl: route('issues.show', $issue, absolute: true),
        );
    }

    /**
     * Collapse whitespace and reduce any URL in a failure message to its host, so the digest
     * (including the URL-free plain text) never carries endpoint paths or query strings.
     */
    private function withoutUrls(string $message): string
    {
        $message = preg_replace_callback(
            '~https?://[^\s<>"\']+?(?=[.,;:)\]]*(?:\s|$))~i',
            function (array $match): string {
                $host = parse_url($match[0], PHP_URL_HOST);

                return is_string($host) && $host !== '' ? $host : '[URL]';
            },
            $message,
        ) ?? $message;

        return trim(preg_replace('/\s+/', ' ', $message) ?? $message);
    }

    private function changesUrl(MonitoredSource $source, CarbonInterface $cutoff): string
    {
        return route('changes.index', [
            'source' => $source->id,
            'date_from' => $cutoff->copy()->timezone((string) config('app.timezone', 'UTC'))->toDateString(),
        ], absolute: true);
    }

    /**
     * @return array{dashboardUrl: string, sourcesUrl: string, issuesUrl: string, changesUrl: string, profileUrl: string}
     */
    private function reportLinks(): array
    {
        return [
            'dashboardUrl' => route('dashboard.index', absolute: true),
            'sourcesUrl' => route('sources.index', absolute: true),
            'issuesUrl' => route('issues.index', ['issue_status' => DatasetIssue::FILTER_ACTIVE], absolute: true),
            'changesUrl' => route('changes.index', absolute: true),
            'profileUrl' => route('profile.edit', absolute: true),
        ];
    }

    private function reportDateLabel(): string
    {
        return now()->timezone(DisplayTimestamp::timezone())->format('D j M Y');
    }

    private function shortTime(?CarbonInterface $timestamp): string
    {
        if ($timestamp === null) {
            return 'an unknown time';
        }

        return $timestamp->copy()->timezone(DisplayTimestamp::timezone())->format('j M H:i');
    }
}
