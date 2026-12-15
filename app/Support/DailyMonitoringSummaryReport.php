<?php

namespace App\Support;

use Illuminate\Support\Str;

/**
 * Structured daily monitoring digest for the subject, inbox preview, HTML and plain-text renderings.
 */
final class DailyMonitoringSummaryReport
{
    public const SEVERITY_ERROR = 'error';

    public const SEVERITY_WARNING = 'warning';

    public const SEVERITY_INFO = 'info';

    public const SEVERITY_CHANGES = 'changes';

    public const SEVERITY_CLEAR = 'clear';

    /** @var list<string> Most severe first. */
    public const SEVERITY_ORDER = [
        self::SEVERITY_ERROR,
        self::SEVERITY_WARNING,
        self::SEVERITY_INFO,
        self::SEVERITY_CHANGES,
        self::SEVERITY_CLEAR,
    ];

    private const PREHEADER_MAX_LENGTH = 180;

    private const PREHEADER_MAX_SITES = 3;

    /** @var list<DailyMonitoringSummarySourceSection> */
    public readonly array $sources;

    /**
     * @param  list<DailyMonitoringSummarySourceSection>  $sources  Ordered by operational priority on construction.
     */
    public function __construct(
        public readonly ?string $emptyMessage,
        public readonly string $title = 'Daily monitoring summary',
        public readonly ?string $periodLabel = null,
        array $sources = [],
        public readonly ?string $reportDateLabel = null,
        public readonly ?string $dashboardUrl = null,
        public readonly ?string $sourcesUrl = null,
        public readonly ?string $issuesUrl = null,
        public readonly ?string $changesUrl = null,
        public readonly ?string $profileUrl = null,
    ) {
        $this->sources = self::sortByPriority($sources);
    }

    /**
     * Failures and errors first, then warnings, information, changes and healthy sites;
     * ties broken by finding counts, then site name and source key.
     *
     * @param  list<DailyMonitoringSummarySourceSection>  $sources
     * @return list<DailyMonitoringSummarySourceSection>
     */
    public static function sortByPriority(array $sources): array
    {
        usort($sources, function (DailyMonitoringSummarySourceSection $a, DailyMonitoringSummarySourceSection $b): int {
            return [
                DailyMonitoringSummarySourceSection::statusRank($a->status),
                -$a->errorFindingCount(),
                -$a->warningFindingCount(),
                -$a->infoCount,
                -$a->changeCount(),
                Str::lower($a->name),
                $a->sourceKey,
            ] <=> [
                DailyMonitoringSummarySourceSection::statusRank($b->status),
                -$b->errorFindingCount(),
                -$b->warningFindingCount(),
                -$b->infoCount,
                -$b->changeCount(),
                Str::lower($b->name),
                $b->sourceKey,
            ];
        });

        return array_values($sources);
    }

    public function hasSources(): bool
    {
        return $this->emptyMessage === null && $this->sources !== [];
    }

    /**
     * Highest severity across all sites. A report with nothing monitored is never "clear".
     */
    public function overallSeverity(): string
    {
        if (! $this->hasSources()) {
            return self::SEVERITY_WARNING;
        }

        $ranks = array_map(
            fn (DailyMonitoringSummarySourceSection $s) => array_search($s->severity(), self::SEVERITY_ORDER, true),
            $this->sources,
        );

        return self::SEVERITY_ORDER[min($ranks)];
    }

    public function errorTotal(): int
    {
        return array_sum(array_map(fn ($s) => $s->errorFindingCount(), $this->sources));
    }

    public function warningTotal(): int
    {
        return array_sum(array_map(fn ($s) => $s->warningFindingCount(), $this->sources));
    }

    public function infoTotal(): int
    {
        return array_sum(array_map(fn ($s) => $s->infoCount, $this->sources));
    }

    public function changeTotal(): int
    {
        return array_sum(array_map(fn ($s) => $s->changeCount(), $this->sources));
    }

    /**
     * @return list<DailyMonitoringSummarySourceSection>
     */
    public function sourcesWithSeverity(string $severity): array
    {
        return array_values(array_filter(
            $this->sources,
            fn (DailyMonitoringSummarySourceSection $s) => $s->severity() === $severity,
        ));
    }

    /**
     * @return list<DailyMonitoringSummarySourceSection>
     */
    public function sourcesWithWarnings(): array
    {
        return array_values(array_filter(
            $this->sources,
            fn (DailyMonitoringSummarySourceSection $s) => $s->warningCount > 0
                || $s->status === DailyMonitoringSummarySourceSection::STATUS_INCOMPLETE,
        ));
    }

    /**
     * @return list<DailyMonitoringSummarySourceSection>
     */
    public function sourcesWithRoutineActivity(): array
    {
        return array_values(array_filter(
            $this->sources,
            fn (DailyMonitoringSummarySourceSection $s) => $s->hasRoutineActivity(),
        ));
    }

    /**
     * Status symbol for the subject line. The wording after it carries the meaning on its own.
     */
    public function subjectSymbol(): string
    {
        return match ($this->overallSeverity()) {
            self::SEVERITY_ERROR => "\u{274C}",
            self::SEVERITY_WARNING => "\u{26A0}\u{FE0F}",
            self::SEVERITY_INFO, self::SEVERITY_CHANGES => "\u{1F535}",
            default => "\u{2705}",
        };
    }

    /**
     * Subject wording without the symbol, for example "2 errors" or "All clear".
     */
    public function subjectSummary(): string
    {
        if (! $this->hasSources()) {
            return 'No monitoring runs';
        }

        return match ($this->overallSeverity()) {
            self::SEVERITY_ERROR => DailyMonitoringSummaryText::plural($this->errorTotal(), 'error'),
            self::SEVERITY_WARNING => DailyMonitoringSummaryText::plural($this->warningTotal(), 'warning'),
            self::SEVERITY_INFO => 'Information only',
            self::SEVERITY_CHANGES => 'Changes detected',
            default => 'All clear',
        };
    }

    public function subject(): string
    {
        return $this->subjectSymbol().' Daily monitoring - '.$this->subjectSummary();
    }

    /**
     * ASCII marker used in plain text, mirroring the HTML status symbols.
     */
    public static function textMarker(string $severity): string
    {
        return match ($severity) {
            self::SEVERITY_ERROR => '[X]',
            self::SEVERITY_WARNING => '[!]',
            self::SEVERITY_INFO, self::SEVERITY_CHANGES => '[i]',
            default => '[OK]',
        };
    }

    public function headline(): string
    {
        if (! $this->hasSources()) {
            return 'No monitoring runs';
        }

        $errors = $this->errorTotal();
        $warnings = $this->warningTotal();

        return match ($this->overallSeverity()) {
            self::SEVERITY_ERROR => DailyMonitoringSummaryText::plural($errors, 'error').($errors === 1 ? ' needs' : ' need').' attention',
            self::SEVERITY_WARNING => DailyMonitoringSummaryText::plural($warnings, 'warning').' to review',
            self::SEVERITY_INFO => 'Information only - no action needed',
            self::SEVERITY_CHANGES => 'Changes detected - no issues found',
            default => 'All clear',
        };
    }

    /**
     * For example "3 sites: 1 failing, 1 with errors and 1 healthy."
     */
    public function sitesSummary(): string
    {
        if (! $this->hasSources()) {
            return (string) $this->emptyMessage;
        }

        $byStatus = [];
        foreach ($this->sources as $source) {
            $byStatus[$source->status] = ($byStatus[$source->status] ?? 0) + 1;
        }

        $parts = [];
        foreach (DailyMonitoringSummarySourceSection::STATUS_PRIORITY as $status) {
            if (! isset($byStatus[$status])) {
                continue;
            }

            $parts[] = $byStatus[$status].' '.match ($status) {
                DailyMonitoringSummarySourceSection::STATUS_FAILING => 'failing',
                DailyMonitoringSummarySourceSection::STATUS_MISSING => 'without a run',
                DailyMonitoringSummarySourceSection::STATUS_ERRORS => 'with errors',
                DailyMonitoringSummarySourceSection::STATUS_INCOMPLETE => 'incomplete',
                DailyMonitoringSummarySourceSection::STATUS_WARNINGS => 'with warnings',
                DailyMonitoringSummarySourceSection::STATUS_RECOVERED => 'recovered',
                DailyMonitoringSummarySourceSection::STATUS_INFO => 'with information',
                DailyMonitoringSummarySourceSection::STATUS_AWAITING_FIRST_RUN => 'awaiting first run',
                DailyMonitoringSummarySourceSection::STATUS_CHANGES => 'with changes',
                default => 'healthy',
            };
        }

        // Website integrity sections sit beside the plot-feed sections, so the count is not a count of sites.
        $websites = count(array_filter($this->sources, fn (DailyMonitoringSummarySourceSection $s) => str_ends_with($s->sourceKey, ':website')));
        $counted = match (true) {
            $websites === 0 => DailyMonitoringSummaryText::plural(count($this->sources), 'site'),
            $websites === count($this->sources) => DailyMonitoringSummaryText::plural($websites, 'website'),
            default => count($this->sources).' feeds and websites',
        };

        return $counted.': '.DailyMonitoringSummaryText::joinList($parts).'.';
    }

    /**
     * One-line context under the banner headline.
     */
    public function bannerDetail(): string
    {
        $detail = $this->sitesSummary();

        if ($this->hasSources()
            && $this->overallSeverity() === self::SEVERITY_ERROR
            && $this->warningTotal() > 0) {
            $detail .= ' Also '.DailyMonitoringSummaryText::plural($this->warningTotal(), 'warning').'.';
        }

        return $detail;
    }

    /**
     * Inbox preview text naming affected sites and their most important findings.
     */
    public function preheader(): string
    {
        if (! $this->hasSources()) {
            return (string) $this->emptyMessage;
        }

        $severity = $this->overallSeverity();

        if ($severity === self::SEVERITY_CLEAR) {
            return sprintf(
                'All %s checked with no issues or changes.',
                DailyMonitoringSummaryText::plural(count($this->sources), 'site'),
            );
        }

        $actionable = in_array($severity, [self::SEVERITY_ERROR, self::SEVERITY_WARNING], true);
        $affected = array_values(array_filter(
            $this->sources,
            fn (DailyMonitoringSummarySourceSection $s) => $actionable
                ? in_array($s->severity(), [self::SEVERITY_ERROR, self::SEVERITY_WARNING], true)
                : $s->severity() !== self::SEVERITY_CLEAR,
        ));

        $parts = [];
        foreach (array_slice($affected, 0, self::PREHEADER_MAX_SITES) as $source) {
            $parts[] = $source->name.': '.$source->shortSummary().'.';
        }

        $more = count($affected) - self::PREHEADER_MAX_SITES;
        if ($more > 0) {
            $parts[] = sprintf('+%d more.', $more);
        }

        $text = ($actionable ? '' : 'No action needed. ').implode(' ', $parts);

        return Str::limit($text, self::PREHEADER_MAX_LENGTH, '...');
    }

    public function toPlainText(): string
    {
        $lines = [];
        $lines[] = self::textMarker($this->overallSeverity()).' Daily monitoring - '.$this->subjectSummary();
        $lines[] = $this->title.($this->reportDateLabel !== null ? ' - '.$this->reportDateLabel : '');

        if (! $this->hasSources()) {
            $lines[] = (string) $this->emptyMessage;

            return implode(PHP_EOL, $lines);
        }

        if ($this->periodLabel !== null) {
            $lines[] = $this->periodLabel;
        }
        $lines[] = $this->bannerDetail();
        $lines[] = '';

        $lines[] = 'SITES';
        foreach ($this->sources as $source) {
            $lines[] = sprintf(
                '%-4s %s - %s',
                self::textMarker($source->severity()),
                $source->name,
                $source->comparisonSummary(),
            );
        }

        $attention = $this->sourcesWithSeverity(self::SEVERITY_ERROR);
        if ($attention !== []) {
            $lines[] = '';
            $lines[] = 'NEEDS ATTENTION';
            foreach ($attention as $source) {
                $lines[] = $source->name.' - '.$source->comparisonSummary();
                if (in_array($source->status, [
                    DailyMonitoringSummarySourceSection::STATUS_FAILING,
                    DailyMonitoringSummarySourceSection::STATUS_MISSING,
                ], true)) {
                    $lines[] = '  '.$source->statusDetail;
                }
                if ($source->failureReason !== null) {
                    $lines[] = '  Reason: '.$source->failureReason;
                }
                foreach ($source->groupsWithSeverity(self::SEVERITY_ERROR) as $group) {
                    $lines[] = '  '.$this->plainGroupLine($group);
                }
            }
        }

        $warnings = $this->sourcesWithWarnings();
        if ($warnings !== []) {
            $lines[] = '';
            $lines[] = 'WARNINGS';
            foreach ($warnings as $source) {
                $lines[] = $source->name.' - '.DailyMonitoringSummaryText::plural($source->warningFindingCount(), 'warning');
                if ($source->status === DailyMonitoringSummarySourceSection::STATUS_INCOMPLETE) {
                    $lines[] = '  '.$source->statusDetail;
                }
                foreach ($source->groupsWithSeverity(self::SEVERITY_WARNING) as $group) {
                    $lines[] = '  '.$this->plainGroupLine($group);
                }
            }
        }

        $routine = $this->sourcesWithRoutineActivity();
        if ($routine !== []) {
            $lines[] = '';
            $lines[] = 'INFORMATION AND CHANGES';
            foreach ($routine as $source) {
                $lines[] = $source->name.': '.$this->routineSummary($source);
            }
        }

        $lines[] = '';
        $lines[] = 'Open Contextual Console for runs, issues and detailed changes.';

        return implode(PHP_EOL, $lines);
    }

    /**
     * Concise sentence for a site's routine information and dataset changes.
     */
    public function routineSummary(DailyMonitoringSummarySourceSection $source): string
    {
        $parts = [];

        if ($source->recoveryDetail !== null) {
            $parts[] = 'Recovered: '.$source->recoveryDetail;
        }

        if ($source->status === DailyMonitoringSummarySourceSection::STATUS_AWAITING_FIRST_RUN) {
            $parts[] = $source->statusDetail;
        }

        if ($source->infoCount > 0) {
            $parts[] = Str::ucfirst($source->infoSummary()).'.';
        }

        if ($source->changeCount() > 0) {
            $parts[] = 'Plots: '.$source->changeSummary().'.';
        }

        return implode(' ', $parts);
    }

    private function plainGroupLine(DailyMonitoringSummaryIssueGroup $group): string
    {
        $line = sprintf('[%s] %s (%d)', $group->severity, trim($group->message), $group->count);

        if ($group->examples !== []) {
            $line .= ': '.implode(', ', array_map(
                fn (DailyMonitoringSummaryIssueLine $example) => $example->label(),
                $group->examples,
            ));

            if ($group->remainingCount() > 0) {
                $line .= sprintf(' and %d more', $group->remainingCount());
            }
        }

        return $line;
    }
}
