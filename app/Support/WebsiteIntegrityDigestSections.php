<?php

namespace App\Support;

use App\Core\Models\WebsiteFinding;
use App\Core\Models\WebsiteInspectionRun;
use App\Core\Models\WebsiteMonitor;
use App\Domains\Housebuilder\WebsiteIntegrity\HousebuilderDevelopmentCheckSuite as Checks;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Daily digest sections for website integrity monitoring: one section per website monitor in
 * report mode, separate from the same source's plot feed section so each has its own coverage.
 * Findings are grouped by rule with entity counts and a few examples. Monitors in observation
 * mode are never reported.
 */
final class WebsiteIntegrityDigestSections
{
    public const ISSUE_TYPE_FINDING_PREFIX = 'website_';

    public const ISSUE_TYPE_COVERAGE_PREFIX = 'website_coverage_';

    public const ISSUE_TYPE_AWAITING = 'website_awaiting_verification';

    public const ISSUE_TYPE_ACKNOWLEDGED = 'website_acknowledged';

    public const ISSUE_TYPE_RESOLVED = 'website_resolved';

    public const ISSUE_TYPE_PUBLISHING_DELAY = 'website_coverage_publishing_delay';

    private const EXAMPLES_PER_GROUP = 3;

    /** Coverage groups reported as warnings; publishing delay is information. */
    private const COVERAGE_MESSAGES = [
        'pages_failed' => 'Pages could not be inspected; their findings are unchanged',
        'evidence_incomplete' => 'Page evidence was incomplete (required scripts did not load or the page kept changing)',
        'values_unreadable' => 'Visible price or postcode could not be read on the page',
        'plot_comparison_unavailable' => 'Starting prices could not be compared with WordPress plot data',
        'inspection_incomplete' => 'The inspection did not complete; changes on these pages could not be verified',
    ];

    /**
     * @return list<DailyMonitoringSummarySourceSection>
     */
    public function build(CarbonInterface $cutoff, int $hours): array
    {
        if (! config('website_integrity.enabled')) {
            return [];
        }

        $monitors = WebsiteMonitor::query()
            ->with('monitoredSource')
            ->where('enabled', true)
            ->where('mode', WebsiteMonitor::MODE_REPORT)
            ->orderBy('monitored_source_id')
            ->get();

        $sections = [];
        foreach ($monitors as $monitor) {
            if ($monitor->monitoredSource !== null) {
                $sections[] = $this->section($monitor, $cutoff, $hours);
            }
        }

        return $sections;
    }

    private function section(WebsiteMonitor $monitor, CarbonInterface $cutoff, int $hours): DailyMonitoringSummarySourceSection
    {
        $source = $monitor->monitoredSource;
        $name = $source->display_label.' website';
        $sourceKey = $source->key.':website';
        $sourceUrl = route('website-integrity.index', ['source' => $source->id], absolute: true);

        // Status and coverage come from full inspections only. A targeted inspection (--page) still
        // updates the findings it evaluates, but it cannot stand in for a failed, overdue or
        // incomplete full inspection; it is mentioned alongside instead.
        $latestRun = WebsiteInspectionRun::query()
            ->where('monitored_source_id', $source->id)
            ->fullCoverage()
            ->latest('id')
            ->first();
        $targetedNote = $this->targetedNote($source->id, $latestRun, $cutoff);

        if ($latestRun === null) {
            $addedDuringPeriod = $monitor->updated_at !== null && $monitor->updated_at->greaterThan($cutoff);

            return new DailyMonitoringSummarySourceSection(
                name: $name,
                sourceKey: $sourceKey,
                status: $addedDuringPeriod
                    ? DailyMonitoringSummarySourceSection::STATUS_AWAITING_FIRST_RUN
                    : DailyMonitoringSummarySourceSection::STATUS_MISSING,
                statusDetail: $this->withNote($addedDuringPeriod
                    ? 'Website monitoring was enabled recently; awaiting its first full inspection.'
                    : 'No full website inspection has run yet.', $targetedNote),
                sourceShowUrl: $sourceUrl,
            );
        }

        $runUrl = route('website-integrity.runs.show', $latestRun, absolute: true);
        $runTime = $this->shortTime($latestRun->finished_at ?? $latestRun->started_at);

        if ($latestRun->started_at === null || $latestRun->started_at->lt($cutoff)) {
            return new DailyMonitoringSummarySourceSection(
                name: $name,
                sourceKey: $sourceKey,
                status: DailyMonitoringSummarySourceSection::STATUS_MISSING,
                statusDetail: $this->withNote(sprintf(
                    'No full website inspection in the last %s. Last full inspection %s at %s.',
                    DailyMonitoringSummaryText::plural($hours, 'hour'),
                    $latestRun->status,
                    $runTime,
                ), $targetedNote),
                sourceShowUrl: $sourceUrl,
                runShowUrl: $runUrl,
            );
        }

        $findings = WebsiteFinding::query()
            ->where('monitored_source_id', $source->id)
            ->orderBy('entity_label')
            ->orderBy('id')
            ->get();

        $reportable = $findings->filter(fn (WebsiteFinding $f) => $f->isConfirmed()
            && $f->review_status === WebsiteFinding::REVIEW_OPEN
            && ! $f->excepted);

        $groups = array_merge(
            $this->findingGroups($reportable, $cutoff),
            $this->coverageGroups($this->latestFinishedRun($source->id, $latestRun)),
            $this->infoGroups($findings, $cutoff),
        );
        $groups = $this->sortGroups($groups);

        $errorCount = $reportable->where('severity', WebsiteFinding::SEVERITY_ERROR)->count();
        $warningCount = $reportable->where('severity', WebsiteFinding::SEVERITY_WARNING)->count()
            + count(array_filter($groups, fn (DailyMonitoringSummaryIssueGroup $g) => $g->severity === 'warning'
                && str_starts_with((string) $g->issueType, self::ISSUE_TYPE_COVERAGE_PREFIX)));
        $infoCount = array_sum(array_map(
            fn (DailyMonitoringSummaryIssueGroup $g) => $g->count,
            array_filter($groups, fn (DailyMonitoringSummaryIssueGroup $g) => $g->severity === 'info'),
        ));

        $failedInPeriod = WebsiteInspectionRun::query()
            ->where('monitored_source_id', $source->id)
            ->fullCoverage()
            ->where('status', WebsiteInspectionRun::STATUS_FAILED)
            ->where('started_at', '>=', $cutoff)
            ->where('id', '<', $latestRun->id)
            ->count();

        $finished = in_array($latestRun->status, [WebsiteInspectionRun::STATUS_COMPLETED, WebsiteInspectionRun::STATUS_PARTIAL], true);
        $abandoned = $latestRun->isAbandoned();
        $recovered = $finished && $failedInPeriod > 0;

        $status = match (true) {
            $latestRun->status === WebsiteInspectionRun::STATUS_FAILED || $abandoned => DailyMonitoringSummarySourceSection::STATUS_FAILING,
            $errorCount > 0 => DailyMonitoringSummarySourceSection::STATUS_ERRORS,
            ! $finished => DailyMonitoringSummarySourceSection::STATUS_INCOMPLETE,
            $warningCount > 0 => DailyMonitoringSummarySourceSection::STATUS_WARNINGS,
            $recovered => DailyMonitoringSummarySourceSection::STATUS_RECOVERED,
            $infoCount > 0 => DailyMonitoringSummarySourceSection::STATUS_INFO,
            default => DailyMonitoringSummarySourceSection::STATUS_HEALTHY,
        };

        $recoveryDetail = $recovered
            ? sprintf(
                '%s in this period, then the latest inspection %s at %s.',
                $failedInPeriod === 1 ? '1 inspection failed' : $failedInPeriod.' inspections failed',
                $latestRun->status,
                $runTime,
            )
            : null;

        $statusDetail = match (true) {
            $status === DailyMonitoringSummarySourceSection::STATUS_FAILING => $abandoned
                ? sprintf('Latest full website inspection did not finish (started %s).', $this->shortTime($latestRun->started_at))
                : sprintf('Latest full website inspection failed at %s.', $runTime),
            ! $finished => 'Latest full website inspection is still running.',
            $status === DailyMonitoringSummarySourceSection::STATUS_RECOVERED => (string) $recoveryDetail,
            default => sprintf(
                'Inspected %d of %s at %s.',
                (int) $latestRun->pages_inspected,
                DailyMonitoringSummaryText::plural((int) $latestRun->pages_planned, 'page'),
                $runTime,
            ),
        };

        $statusDetail = $this->withNote($statusDetail, $targetedNote);

        $failureReason = $status === DailyMonitoringSummarySourceSection::STATUS_FAILING
            ? Str::limit($this->withoutUrls((string) ($latestRun->error_message ?? 'The inspection did not finish.')), 240, '...')
            : null;

        return new DailyMonitoringSummarySourceSection(
            name: $name,
            sourceKey: $sourceKey,
            status: $status,
            statusDetail: $statusDetail,
            sourceShowUrl: $sourceUrl,
            runShowUrl: $runUrl,
            failureReason: $failureReason,
            failureIssueUrl: $failureReason !== null ? $runUrl : null,
            errorCount: $errorCount,
            warningCount: $warningCount,
            infoCount: $infoCount,
            issueGroups: $groups,
            recoveryDetail: $recoveryDetail,
            findingsRunShowUrl: $runUrl,
        );
    }

    /**
     * @param  Collection<int, WebsiteFinding>  $findings
     * @return list<DailyMonitoringSummaryIssueGroup>
     */
    private function findingGroups(Collection $findings, CarbonInterface $cutoff): array
    {
        return $findings
            ->groupBy(fn (WebsiteFinding $f) => implode("\0", [$f->severity, $f->rule, $f->kind, (string) $f->expected_origin]))
            ->map(function (Collection $group) use ($cutoff): DailyMonitoringSummaryIssueGroup {
                /** @var WebsiteFinding $first */
                $first = $group->first();

                return new DailyMonitoringSummaryIssueGroup(
                    severity: (string) $first->severity,
                    issueType: self::ISSUE_TYPE_FINDING_PREFIX.$first->rule,
                    message: self::groupMessage($first),
                    count: $group->count(),
                    examples: $group
                        ->take(self::EXAMPLES_PER_GROUP)
                        ->map(fn (WebsiteFinding $f) => new DailyMonitoringSummaryIssueLine(
                            severity: (string) $f->severity,
                            issueType: self::ISSUE_TYPE_FINDING_PREFIX.$f->rule,
                            message: (string) $f->message,
                            transition: self::transition($f, $cutoff),
                            entityLabel: self::exampleLabel($f),
                            issueShowUrl: route('website-integrity.findings.show', $f, absolute: true),
                        ))
                        ->values()
                        ->all(),
                );
            })
            ->values()
            ->all();
    }

    /**
     * @return list<DailyMonitoringSummaryIssueGroup>
     */
    private function coverageGroups(?WebsiteInspectionRun $run): array
    {
        if ($run === null) {
            return [];
        }

        $entities = is_array($run->summary['coverage_entities'] ?? null) ? $run->summary['coverage_entities'] : [];
        $labels = [];
        foreach ((array) ($run->summary['pages'] ?? []) as $page) {
            if (is_array($page) && isset($page['key'])) {
                $labels[(string) $page['key']] = (string) ($page['label'] ?? $page['key']);
            }
        }

        $groups = [];
        foreach (self::COVERAGE_MESSAGES as $key => $message) {
            $keys = array_values(array_filter((array) ($entities[$key] ?? []), 'is_string'));
            if ($keys === []) {
                continue;
            }

            if ($key === 'plot_comparison_unavailable' && is_string($run->summary['feed']['feed_detail'] ?? null)
                && ($run->summary['feed']['status'] ?? null) !== WebsiteInspectionRun::FEED_FRESH) {
                $message .= ': '.rtrim((string) $run->summary['feed']['feed_detail'], '.');
            }

            $groups[] = new DailyMonitoringSummaryIssueGroup(
                severity: 'warning',
                issueType: self::ISSUE_TYPE_COVERAGE_PREFIX.$key,
                message: $message,
                count: count($keys),
                examples: array_map(fn (string $k) => new DailyMonitoringSummaryIssueLine(
                    severity: 'warning',
                    issueType: self::ISSUE_TYPE_COVERAGE_PREFIX.$key,
                    message: $message,
                    transition: null,
                    entityLabel: $labels[$k] ?? $k,
                    issueShowUrl: route('website-integrity.runs.show', $run, absolute: true),
                ), array_slice($keys, 0, self::EXAMPLES_PER_GROUP)),
            );
        }

        // A batch error with no page-level coverage entry must still prevent an all-clear.
        if ($groups === [] && $run->status === WebsiteInspectionRun::STATUS_PARTIAL && $run->error_message !== null) {
            $message = 'The inspection did not complete: '.Str::limit($this->withoutUrls((string) $run->error_message), 160, '...');
            $groups[] = new DailyMonitoringSummaryIssueGroup(
                severity: 'warning',
                issueType: self::ISSUE_TYPE_COVERAGE_PREFIX.'inspection_incomplete',
                message: $message,
                count: 1,
                examples: [new DailyMonitoringSummaryIssueLine(
                    severity: 'warning',
                    issueType: self::ISSUE_TYPE_COVERAGE_PREFIX.'inspection_incomplete',
                    message: $message,
                    transition: null,
                    entityLabel: 'Inspection #'.$run->id,
                    issueShowUrl: route('website-integrity.runs.show', $run, absolute: true),
                )],
            );
        }

        $delayed = array_values(array_filter((array) ($entities['publishing_delay'] ?? []), 'is_string'));
        if ($delayed !== []) {
            $groups[] = new DailyMonitoringSummaryIssueGroup(
                severity: 'info',
                issueType: self::ISSUE_TYPE_PUBLISHING_DELAY,
                message: 'Plot changes too recent to compare with the website',
                count: count($delayed),
            );
        }

        return $groups;
    }

    /**
     * @param  Collection<int, WebsiteFinding>  $findings
     * @return list<DailyMonitoringSummaryIssueGroup>
     */
    private function infoGroups(Collection $findings, CarbonInterface $cutoff): array
    {
        $groups = [];

        $awaiting = $findings->filter(fn (WebsiteFinding $f) => $f->state === WebsiteFinding::STATE_UNVERIFIED
            && $f->review_status === WebsiteFinding::REVIEW_OPEN && ! $f->excepted)->count();
        if ($awaiting > 0) {
            $groups[] = new DailyMonitoringSummaryIssueGroup('info', self::ISSUE_TYPE_AWAITING, 'Possible discrepancies awaiting verification', $awaiting);
        }

        $acknowledged = $findings->filter(fn (WebsiteFinding $f) => $f->isConfirmed()
            && $f->review_status === WebsiteFinding::REVIEW_ACKNOWLEDGED && ! $f->excepted)->count();
        if ($acknowledged > 0) {
            $groups[] = new DailyMonitoringSummaryIssueGroup('info', self::ISSUE_TYPE_ACKNOWLEDGED, 'Acknowledged discrepancies still present', $acknowledged);
        }

        $resolved = $findings->filter(fn (WebsiteFinding $f) => $f->state === WebsiteFinding::STATE_RESOLVED
            && $f->resolved_at !== null && $f->resolved_at->greaterThanOrEqualTo($cutoff))->count();
        if ($resolved > 0) {
            $groups[] = new DailyMonitoringSummaryIssueGroup('info', self::ISSUE_TYPE_RESOLVED, 'Discrepancies resolved (recovery verified)', $resolved);
        }

        return $groups;
    }

    /**
     * Targeted inspections in the period since the latest full inspection, described so the reader
     * can see they happened without mistaking them for coverage.
     */
    private function targetedNote(int $sourceId, ?WebsiteInspectionRun $latestFull, CarbonInterface $cutoff): ?string
    {
        $runs = WebsiteInspectionRun::query()
            ->where('monitored_source_id', $sourceId)
            ->where('scope', WebsiteInspectionRun::SCOPE_TARGETED)
            ->where('started_at', '>=', $cutoff)
            ->when($latestFull !== null, fn ($q) => $q->where('id', '>', $latestFull->id))
            ->orderByDesc('id')
            ->get();

        if ($runs->isEmpty()) {
            return null;
        }

        $latest = $runs->first();
        $count = $runs->count();
        $when = $latestFull !== null ? 'since the last full inspection' : 'in this period';
        $latestText = sprintf(
            '%s at %s, %s',
            DailyMonitoringSummaryText::plural((int) $latest->pages_planned, 'page'),
            $this->shortTime($latest->finished_at ?? $latest->started_at),
            $latest->status,
        );

        return $count === 1
            ? sprintf('A targeted inspection ran %s (%s); it does not count as a full inspection.', $when, $latestText)
            : sprintf('%d targeted inspections ran %s (latest: %s); they do not count as a full inspection.', $count, $when, $latestText);
    }

    private function withNote(string $detail, ?string $note): string
    {
        return $note === null ? $detail : $detail.' '.$note;
    }

    private function latestFinishedRun(int $sourceId, WebsiteInspectionRun $latest): ?WebsiteInspectionRun
    {
        if (in_array($latest->status, [WebsiteInspectionRun::STATUS_COMPLETED, WebsiteInspectionRun::STATUS_PARTIAL], true)) {
            return $latest;
        }

        return null;
    }

    /**
     * @param  list<DailyMonitoringSummaryIssueGroup>  $groups
     * @return list<DailyMonitoringSummaryIssueGroup>
     */
    private function sortGroups(array $groups): array
    {
        $rank = ['error' => 0, 'warning' => 1, 'info' => 2];
        usort($groups, fn (DailyMonitoringSummaryIssueGroup $a, DailyMonitoringSummaryIssueGroup $b) => [
            $rank[$a->severity] ?? 3, str_starts_with((string) $a->issueType, self::ISSUE_TYPE_COVERAGE_PREFIX) ? 1 : 0, -$a->count, $a->message,
        ] <=> [
            $rank[$b->severity] ?? 3, str_starts_with((string) $b->issueType, self::ISSUE_TYPE_COVERAGE_PREFIX) ? 1 : 0, -$b->count, $b->message,
        ]);

        return $groups;
    }

    public static function groupMessage(WebsiteFinding $finding): string
    {
        $fromPlots = $finding->expected_origin === Checks::ORIGIN_PLOT_DATA;

        return match ($finding->rule.'/'.$finding->kind) {
            Checks::RULE_PRICE_STRUCTURED.'/mismatch' => $fromPlots
                ? 'Structured data starting price differs from the lowest available plot price in WordPress plot data'
                : 'Structured data starting price differs from the price shown on the page',
            Checks::RULE_PRICE_STRUCTURED.'/missing' => 'Structured data has no starting price',
            Checks::RULE_PRICE_STRUCTURED.'/unexpected' => 'Structured data states a starting price where none is expected',
            Checks::RULE_PRICE_STRUCTURED.'/conflicting' => 'Structured data states conflicting starting prices',
            Checks::RULE_PRICE_STRUCTURED.'/invalid' => 'Structured data starting price is not a valid amount',
            Checks::RULE_PRICE_STRUCTURED.'/currency' => 'Structured data starting price is in the wrong currency',
            Checks::RULE_PRICE_VISIBLE.'/mismatch' => 'Website starting price differs from the lowest available plot price in WordPress plot data',
            Checks::RULE_PRICE_VISIBLE.'/missing' => 'Website shows no starting price although WordPress plot data has available plots',
            Checks::RULE_PRICE_VISIBLE.'/unexpected' => 'Website shows a starting price although WordPress plot data has no available plot',
            Checks::RULE_POSTCODE_STRUCTURED.'/mismatch', Checks::RULE_POSTCODE_STRUCTURED.'/conflicting' => $finding->severity === WebsiteFinding::SEVERITY_ERROR
                ? 'Structured data postcode differs from the development postcode'
                : 'Structured data postcode differs from the development postcode (review: the addresses may have different roles)',
            Checks::RULE_POSTCODE_STRUCTURED.'/missing' => 'Structured data has no postcode',
            Checks::RULE_POSTCODE_VISIBLE.'/mismatch' => 'Postcode shown on the page differs from the configured development postcode',
            Checks::RULE_STRUCTURED_ENTITY.'/missing' => 'No structured data for the development on the rendered page',
            Checks::RULE_STRUCTURED_SYNTAX.'/invalid' => 'Structured data on the rendered page cannot be parsed',
            default => Str::ucfirst(str_replace('_', ' ', (string) $finding->rule)).' ('.$finding->kind.')',
        };
    }

    public static function exampleLabel(WebsiteFinding $finding): string
    {
        $label = (string) $finding->entity_label;

        if ($finding->observed_value !== null && $finding->expected_value !== null) {
            return $label.': '.$finding->observed_value.' vs '.$finding->expected_value;
        }

        return $label;
    }

    public static function transition(WebsiteFinding $finding, CarbonInterface $cutoff): ?string
    {
        $confirmedInPeriod = $finding->confirmed_at !== null && $finding->confirmed_at->greaterThanOrEqualTo($cutoff);

        return match (true) {
            $confirmedInPeriod && (int) $finding->recurrence_count > 0 => 'recurred',
            $confirmedInPeriod && ! $finding->is_baseline => 'new',
            $finding->materially_changed_at !== null && $finding->materially_changed_at->greaterThanOrEqualTo($cutoff) => 'changed',
            default => null,
        };
    }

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

    private function shortTime(?CarbonInterface $timestamp): string
    {
        if ($timestamp === null) {
            return 'an unknown time';
        }

        return $timestamp->copy()->timezone(DisplayTimestamp::timezone())->format('j M H:i');
    }
}
