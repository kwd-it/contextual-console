<?php

use App\Core\Models\DatasetComparisonRun;
use App\Core\Models\MonitoredSource;
use App\Core\Models\WebsiteFinding;
use App\Core\Models\WebsiteInspectionRun;
use App\Core\Models\WebsiteMonitor;
use App\Domains\Housebuilder\WebsiteIntegrity\HousebuilderDevelopmentCheckSuite as Checks;
use App\Support\DailyMonitoringSummaryBuilder;
use App\Support\DailyMonitoringSummaryReport;
use App\Support\DailyMonitoringSummarySourceSection as Section;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\WebsiteIntegrity\Scenario;

uses(RefreshDatabase::class);

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-12-15 06:30:00', 'UTC'));
    config()->set('app.url', 'https://console.example.test');
    config()->set('website_integrity.enabled', true);

    $this->source = Scenario::source();
    Scenario::snapshot($this->source, [], 30);
    $this->monitor = Scenario::monitor($this->source, Scenario::config([Scenario::development('meadow-view', 'Meadow View')]));
    $this->monitor->forceFill(['updated_at' => now()->subDays(10)])->save();
});

afterEach(function () {
    Carbon::setTestNow();
});

function wiDigestRun(MonitoredSource $source, string $status = WebsiteInspectionRun::STATUS_COMPLETED, int $minutesAgo = 20, array $summary = [], int $planned = 1): WebsiteInspectionRun
{
    $failed = (int) ($summary['_pages_failed'] ?? 0);
    unset($summary['_pages_failed']);

    return WebsiteInspectionRun::create([
        'monitored_source_id' => $source->id,
        'trigger' => 'scheduled',
        'mode' => 'report',
        'status' => $status,
        'started_at' => now()->subMinutes($minutesAgo),
        'finished_at' => now()->subMinutes($minutesAgo - 2),
        'pages_planned' => $planned,
        'pages_inspected' => $status === WebsiteInspectionRun::STATUS_FAILED ? 0 : $planned - $failed,
        'pages_failed' => $status === WebsiteInspectionRun::STATUS_FAILED ? $planned : $failed,
        'feed_status' => 'fresh',
        'error_message' => $status === WebsiteInspectionRun::STATUS_FAILED ? 'Browser process could not be started: https://internal.example.test/path?token=x not found' : null,
        'summary' => array_merge(['pages' => [['key' => 'meadow-view', 'label' => 'Meadow View']], 'coverage' => [], 'coverage_entities' => [], 'feed' => ['status' => 'fresh']], $summary),
    ]);
}

function wiDigestFinding(MonitoredSource $source, string $entity, array $attributes = []): WebsiteFinding
{
    return WebsiteFinding::create(array_merge([
        'monitored_source_id' => $source->id,
        'identity' => 'development:'.$entity.'|'.Checks::RULE_PRICE_STRUCTURED.'|offers.lowPrice',
        'entity_type' => 'development',
        'entity_key' => $entity,
        'entity_label' => ucwords(str_replace('-', ' ', $entity)),
        'rule' => Checks::RULE_PRICE_STRUCTURED,
        'field' => 'offers.lowPrice',
        'kind' => 'mismatch',
        'severity' => WebsiteFinding::SEVERITY_ERROR,
        'state' => WebsiteFinding::STATE_ACTIVE,
        'review_status' => WebsiteFinding::REVIEW_OPEN,
        'excepted' => false,
        'is_baseline' => false,
        'message' => 'Structured data starting price differs.',
        'expected_value' => 'GBP 410,000',
        'expected_origin' => Checks::ORIGIN_VISIBLE,
        'observed_value' => 'GBP 355,000',
        'observed_origin' => 'structured_data:injected',
        'first_detected_at' => now()->subHours(2),
        'last_detected_at' => now()->subMinutes(20),
        'confirmed_at' => now()->subMinutes(18),
    ], $attributes));
}

function wiDigest(): DailyMonitoringSummaryReport
{
    return app(DailyMonitoringSummaryBuilder::class)->buildReport(24);
}

function wiWebsiteSection(DailyMonitoringSummaryReport $report): ?Section
{
    foreach ($report->sources as $section) {
        if (str_ends_with($section->sourceKey, ':website')) {
            return $section;
        }
    }

    return null;
}

it('adds nothing to the digest while the feature is switched off', function () {
    config()->set('website_integrity.enabled', false);
    wiDigestRun($this->source);
    wiDigestFinding($this->source, 'meadow-view');

    $report = wiDigest();

    expect(wiWebsiteSection($report))->toBeNull()
        ->and($report->sources)->toHaveCount(1)
        ->and($report->subjectSummary())->toBe('All clear');
});

it('stays silent for monitors in observation mode or disabled', function (string $mode, bool $enabled) {
    $this->monitor->update(['mode' => $mode, 'enabled' => $enabled]);
    wiDigestRun($this->source);
    wiDigestFinding($this->source, 'meadow-view');

    expect(wiWebsiteSection(wiDigest()))->toBeNull();
})->with([
    'observation mode' => [WebsiteMonitor::MODE_OBSERVE, true],
    'disabled' => [WebsiteMonitor::MODE_REPORT, false],
]);

it('reports confirmed mismatches as errors grouped by check with examples and links', function () {
    wiDigestRun($this->source);
    wiDigestFinding($this->source, 'meadow-view');

    $report = wiDigest();
    $section = wiWebsiteSection($report);

    expect($section->name)->toBe('Example Homes website')
        ->and($section->status)->toBe(Section::STATUS_ERRORS)
        ->and($section->errorCount)->toBe(1)
        ->and($report->subject())->toContain('1 error')
        ->and($section->issueGroups[0]->message)->toBe('Structured data starting price differs from the price shown on the page')
        ->and($section->issueGroups[0]->examples[0]->label())->toBe('Meadow View: GBP 355,000 vs GBP 410,000 (new)')
        ->and($section->issueGroups[0]->examples[0]->issueShowUrl)->toContain('/website-integrity/findings/');
});

it('keeps website coverage separate from the plot feed section', function () {
    DatasetComparisonRun::create(['source_id' => $this->source->id, 'status' => 'failed', 'started_at' => now()->subMinutes(25), 'finished_at' => now()->subMinutes(25)]);
    wiDigestRun($this->source);
    wiDigestFinding($this->source, 'meadow-view');

    $report = wiDigest();
    $keys = array_map(fn (Section $s) => $s->sourceKey.'='.$s->status, $report->sources);

    expect($keys)->toContain('example-homes=failing')
        ->and($keys)->toContain('example-homes:website=errors')
        ->and($report->sitesSummary())->toBe('2 feeds and websites: 1 failing and 1 with errors.');
});

it('never reports all clear when website coverage is incomplete', function () {
    wiDigestRun($this->source, WebsiteInspectionRun::STATUS_PARTIAL, summary: [
        '_pages_failed' => 1,
        'coverage' => ['pages_failed' => 1],
        'coverage_entities' => ['pages_failed' => ['meadow-view']],
    ], planned: 2);

    $report = wiDigest();
    $section = wiWebsiteSection($report);

    expect($section->status)->toBe(Section::STATUS_WARNINGS)
        ->and($section->issueGroups[0]->message)->toContain('Pages could not be inspected')
        ->and($section->issueGroups[0]->examples[0]->label())->toBe('Meadow View')
        ->and($report->subjectSummary())->not->toBe('All clear');
});

it('reports a failed inspection as failing with a reason that carries no URLs', function () {
    wiDigestRun($this->source, WebsiteInspectionRun::STATUS_FAILED);
    wiDigestFinding($this->source, 'meadow-view');

    $section = wiWebsiteSection(wiDigest());

    expect($section->status)->toBe(Section::STATUS_FAILING)
        ->and($section->failureReason)->toContain('internal.example.test')
        ->and($section->failureReason)->not->toContain('token=')
        ->and($section->errorFindingCount())->toBe(2);
});

it('reports a missing inspection when none ran in the period', function () {
    wiDigestRun($this->source, minutesAgo: 60 * 30);

    $section = wiWebsiteSection(wiDigest());

    expect($section->status)->toBe(Section::STATUS_MISSING)
        ->and($section->statusDetail)->toContain('No full website inspection in the last 24 hours');
});

it('shows recovery from a failed inspection and verified recoveries as information', function () {
    wiDigestRun($this->source, WebsiteInspectionRun::STATUS_FAILED, 300);
    wiDigestRun($this->source);
    wiDigestFinding($this->source, 'meadow-view', ['state' => WebsiteFinding::STATE_RESOLVED, 'resolved_at' => now()->subMinutes(15)]);

    $report = wiDigest();
    $section = wiWebsiteSection($report);

    expect($section->status)->toBe(Section::STATUS_RECOVERED)
        ->and($section->recoveryDetail)->toContain('1 inspection failed')
        ->and($report->routineSummary($section))->toContain('1 discrepancy resolved');
});

it('reports unverified and acknowledged findings as information only', function () {
    wiDigestRun($this->source);
    wiDigestFinding($this->source, 'meadow-view', ['state' => WebsiteFinding::STATE_UNVERIFIED, 'confirmed_at' => null]);
    wiDigestFinding($this->source, 'orchard-rise', ['review_status' => WebsiteFinding::REVIEW_ACKNOWLEDGED]);
    wiDigestFinding($this->source, 'chapel-fields', ['review_status' => WebsiteFinding::REVIEW_SUPPRESSED]);
    wiDigestFinding($this->source, 'elm-green', ['excepted' => true, 'exception_reason' => 'Intended.']);

    $report = wiDigest();
    $section = wiWebsiteSection($report);

    expect($section->status)->toBe(Section::STATUS_INFO)
        ->and($section->errorCount)->toBe(0)
        ->and($section->infoSummary())->toBe('1 acknowledged discrepancy still present and 1 discrepancy awaiting verification')
        ->and($report->subjectSummary())->toBe('Information only');
});

it('groups many affected pages into one line with a count', function () {
    wiDigestRun($this->source, planned: 40);
    foreach (range(1, 40) as $i) {
        wiDigestFinding($this->source, sprintf('development-%02d', $i));
    }

    $report = wiDigest();
    $section = wiWebsiteSection($report);
    $text = $report->toPlainText();

    expect($section->issueGroups)->toHaveCount(1)
        ->and($section->issueGroups[0]->count)->toBe(40)
        ->and($section->issueGroups[0]->examples)->toHaveCount(3)
        ->and($text)->toContain('(40): Development 01: GBP 355,000 vs GBP 410,000 (new)')
        ->and($text)->toContain('and 37 more')
        ->and(substr_count($text, 'Development '))->toBe(3);
});

it('renders website sections in the HTML email without changing its layout', function () {
    wiDigestRun($this->source);
    wiDigestFinding($this->source, 'meadow-view');

    $html = view('emails.contextual-console.daily-summary-html', ['report' => wiDigest()])->render();

    expect($html)->toContain('Example Homes website')
        ->and($html)->toContain('Structured data starting price differs from the price shown on the page')
        ->and($html)->toContain('/website-integrity/findings/');
});

it('reports a website-only installation even when no plot runs exist', function () {
    DatasetComparisonRun::query()->delete();
    $this->source->update(['endpoint_url' => null]);
    wiDigestRun($this->source);

    $report = wiDigest();

    expect($report->hasSources())->toBeTrue()
        ->and($report->sitesSummary())->toBe('1 website: 1 healthy.')
        ->and(wiWebsiteSection($report)->status)->toBe(Section::STATUS_HEALTHY);
});
