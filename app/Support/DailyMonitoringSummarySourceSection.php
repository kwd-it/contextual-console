<?php

namespace App\Support;

/**
 * One monitored site in the daily digest: its operational status for the period,
 * comparable counts and the grouped findings behind them.
 */
final class DailyMonitoringSummarySourceSection
{
    /** The source's most recent run failed and no later run has succeeded. */
    public const STATUS_FAILING = 'failing';

    /** A scheduled source had no monitoring run at all in the period. */
    public const STATUS_MISSING = 'missing';

    public const STATUS_ERRORS = 'errors';

    /** The latest run in the period ended in a status other than completed, baseline or failed. */
    public const STATUS_INCOMPLETE = 'incomplete';

    public const STATUS_WARNINGS = 'warnings';

    /** A run in the period failed, but the source's latest run has since succeeded. */
    public const STATUS_RECOVERED = 'recovered';

    public const STATUS_INFO = 'info';

    /** A scheduled source added during the period that has not been run yet. */
    public const STATUS_AWAITING_FIRST_RUN = 'awaiting_first_run';

    public const STATUS_CHANGES = 'changes';

    public const STATUS_HEALTHY = 'healthy';

    /**
     * Operational priority, most urgent first.
     *
     * @var list<string>
     */
    public const STATUS_PRIORITY = [
        self::STATUS_FAILING,
        self::STATUS_MISSING,
        self::STATUS_ERRORS,
        self::STATUS_INCOMPLETE,
        self::STATUS_WARNINGS,
        self::STATUS_RECOVERED,
        self::STATUS_INFO,
        self::STATUS_AWAITING_FIRST_RUN,
        self::STATUS_CHANGES,
        self::STATUS_HEALTHY,
    ];

    /**
     * @param  list<DailyMonitoringSummaryIssueGroup>  $issueGroups  Data-quality and change findings; the run failure itself is carried by $failureReason.
     */
    public function __construct(
        public readonly string $name,
        public readonly string $sourceKey,
        public readonly string $status,
        public readonly string $statusDetail,
        public readonly ?string $sourceShowUrl = null,
        public readonly ?string $runShowUrl = null,
        public readonly ?string $changesUrl = null,
        public readonly ?string $failureReason = null,
        public readonly ?string $failureIssueUrl = null,
        public readonly int $added = 0,
        public readonly int $removed = 0,
        public readonly int $changed = 0,
        public readonly int $errorCount = 0,
        public readonly int $warningCount = 0,
        public readonly int $infoCount = 0,
        public readonly bool $hasActiveFailureIssue = false,
        public readonly array $issueGroups = [],
        public readonly ?string $recoveryDetail = null,
        public readonly ?string $findingsRunShowUrl = null,
    ) {}

    /**
     * The run whose findings and changes this section counts (the latest run in the period).
     */
    public function findingsRunUrl(): ?string
    {
        return $this->findingsRunShowUrl ?? $this->runShowUrl;
    }

    public static function severityForStatus(string $status): string
    {
        return match ($status) {
            self::STATUS_FAILING, self::STATUS_MISSING, self::STATUS_ERRORS => DailyMonitoringSummaryReport::SEVERITY_ERROR,
            self::STATUS_INCOMPLETE, self::STATUS_WARNINGS => DailyMonitoringSummaryReport::SEVERITY_WARNING,
            self::STATUS_RECOVERED, self::STATUS_INFO, self::STATUS_AWAITING_FIRST_RUN => DailyMonitoringSummaryReport::SEVERITY_INFO,
            self::STATUS_CHANGES => DailyMonitoringSummaryReport::SEVERITY_CHANGES,
            default => DailyMonitoringSummaryReport::SEVERITY_CLEAR,
        };
    }

    public static function statusRank(string $status): int
    {
        $rank = array_search($status, self::STATUS_PRIORITY, true);

        return $rank === false ? count(self::STATUS_PRIORITY) : $rank;
    }

    public function severity(): string
    {
        return self::severityForStatus($this->status);
    }

    public function statusLabel(): string
    {
        return match ($this->status) {
            self::STATUS_FAILING => 'Run failed',
            self::STATUS_MISSING => 'No run',
            self::STATUS_ERRORS => 'Errors',
            self::STATUS_INCOMPLETE => 'Run incomplete',
            self::STATUS_WARNINGS => 'Warnings',
            self::STATUS_RECOVERED => 'Recovered',
            self::STATUS_INFO => 'Information',
            self::STATUS_AWAITING_FIRST_RUN => 'Awaiting first run',
            self::STATUS_CHANGES => 'Changes',
            default => 'Healthy',
        };
    }

    /**
     * Error findings for the subject and banner: active error issues, plus one for a current
     * failure or missing run that no active issue represents (for example an ignored failure).
     */
    public function errorFindingCount(): int
    {
        $count = $this->errorCount;

        if ($this->status === self::STATUS_MISSING
            || ($this->status === self::STATUS_FAILING && ! $this->hasActiveFailureIssue)) {
            $count++;
        }

        return $count;
    }

    /**
     * Warning findings: active warning issues, plus one for a run that did not finish.
     */
    public function warningFindingCount(): int
    {
        return $this->warningCount + ($this->status === self::STATUS_INCOMPLETE ? 1 : 0);
    }

    public function changeCount(): int
    {
        return $this->added + $this->removed + $this->changed;
    }

    /**
     * For example "3 added, 1 removed and 8 changed", or '' when nothing changed.
     */
    public function changeSummary(): string
    {
        return DailyMonitoringSummaryText::joinList(array_values(array_filter([
            $this->added > 0 ? $this->added.' added' : '',
            $this->removed > 0 ? $this->removed.' removed' : '',
            $this->changed > 0 ? $this->changed.' changed' : '',
        ])));
    }

    /**
     * For example "6 price changes and 2 status changes", or '' when there are no info findings.
     */
    public function infoSummary(): string
    {
        return DailyMonitoringSummaryText::joinList(array_map(
            fn (DailyMonitoringSummaryIssueGroup $group) => $group->countPhrase(),
            $this->groupsWithSeverity(DailyMonitoringSummaryReport::SEVERITY_INFO),
        ));
    }

    /**
     * @return list<DailyMonitoringSummaryIssueGroup>
     */
    public function groupsWithSeverity(string $severity): array
    {
        return array_values(array_filter(
            $this->issueGroups,
            fn (DailyMonitoringSummaryIssueGroup $group) => $group->severity === $severity,
        ));
    }

    /**
     * Whether the site has anything for the routine information and changes section.
     */
    public function hasRoutineActivity(): bool
    {
        return $this->infoCount > 0
            || $this->changeCount() > 0
            || $this->recoveryDetail !== null
            || $this->status === self::STATUS_AWAITING_FIRST_RUN;
    }

    /**
     * Status wording for the site list: counts where they say more than the label, otherwise the label.
     */
    public function comparisonSummary(): string
    {
        $summary = in_array($this->status, [self::STATUS_ERRORS, self::STATUS_WARNINGS, self::STATUS_INFO, self::STATUS_CHANGES], true)
            ? $this->shortSummary()
            : '';

        return $summary !== '' ? ucfirst($summary) : $this->statusLabel();
    }

    /**
     * Short status phrase for the inbox preview and plain text, for example "2 errors, 1 warning".
     */
    public function shortSummary(): string
    {
        $counts = DailyMonitoringSummaryText::joinList(array_values(array_filter([
            $this->errorCount > 0 ? DailyMonitoringSummaryText::plural($this->errorCount, 'error') : '',
            $this->warningCount > 0 ? DailyMonitoringSummaryText::plural($this->warningCount, 'warning') : '',
        ])));

        return match ($this->status) {
            self::STATUS_FAILING => 'run failed',
            self::STATUS_MISSING => 'no monitoring run',
            self::STATUS_INCOMPLETE => 'run incomplete'.($counts !== '' ? ', '.$counts : ''),
            self::STATUS_ERRORS, self::STATUS_WARNINGS => $counts,
            self::STATUS_RECOVERED => 'recovered from a failed run',
            self::STATUS_AWAITING_FIRST_RUN => 'awaiting first run',
            self::STATUS_INFO => $this->infoSummary(),
            self::STATUS_CHANGES => DailyMonitoringSummaryText::plural($this->changeCount(), 'plot change'),
            default => 'healthy',
        };
    }
}
