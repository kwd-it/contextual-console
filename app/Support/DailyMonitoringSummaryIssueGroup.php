<?php

namespace App\Support;

use App\Domains\Housebuilder\Services\PlotDatasetChangeLogIssueCreator;

/**
 * Active issues of one severity, type and message on a source's latest run in the period,
 * summarised for the daily digest instead of being listed one by one.
 */
final class DailyMonitoringSummaryIssueGroup
{
    /**
     * @param  list<DailyMonitoringSummaryIssueLine>  $examples
     */
    public function __construct(
        public readonly string $severity,
        public readonly ?string $issueType,
        public readonly string $message,
        public readonly int $count,
        public readonly array $examples = [],
    ) {}

    /**
     * Short count phrase for routine findings, for example "6 price changes".
     */
    public function countPhrase(): string
    {
        return match ($this->issueType) {
            PlotDatasetChangeLogIssueCreator::ISSUE_TYPE_PLOT_PRICE_CHANGED => DailyMonitoringSummaryText::plural($this->count, 'price change'),
            PlotDatasetChangeLogIssueCreator::ISSUE_TYPE_PLOT_STATUS_CHANGED => DailyMonitoringSummaryText::plural($this->count, 'status change'),
            PlotDatasetChangeLogIssueCreator::ISSUE_TYPE_PLOT_REMOVED_FROM_SOURCE => DailyMonitoringSummaryText::plural($this->count, 'plot removed', 'plots removed'),
            WebsiteIntegrityDigestSections::ISSUE_TYPE_AWAITING => DailyMonitoringSummaryText::plural($this->count, 'discrepancy awaiting verification', 'discrepancies awaiting verification'),
            WebsiteIntegrityDigestSections::ISSUE_TYPE_ACKNOWLEDGED => DailyMonitoringSummaryText::plural($this->count, 'acknowledged discrepancy still present', 'acknowledged discrepancies still present'),
            WebsiteIntegrityDigestSections::ISSUE_TYPE_RESOLVED => DailyMonitoringSummaryText::plural($this->count, 'discrepancy resolved', 'discrepancies resolved'),
            WebsiteIntegrityDigestSections::ISSUE_TYPE_PUBLISHING_DELAY => DailyMonitoringSummaryText::plural($this->count, 'development with plot changes awaiting publication', 'developments with plot changes awaiting publication'),
            default => sprintf('%d x %s', $this->count, rtrim(trim($this->message), '.')),
        };
    }

    public function remainingCount(): int
    {
        return max(0, $this->count - count($this->examples));
    }
}
