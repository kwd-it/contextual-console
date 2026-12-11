<?php

use App\Core\Models\DatasetComparisonRun;
use App\Core\Models\DatasetIssue;
use App\Core\Models\DatasetSnapshot;
use App\Core\Models\MonitoredSource;
use App\Core\Services\SourceRunFailedIssueService;
use App\Mail\ContextualConsoleDailySummaryMail;
use App\Support\DailyMonitoringSummaryBuilder;
use App\Support\DailyMonitoringSummaryReport;
use App\Support\DailyMonitoringSummarySourceSection as Section;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-12-11 06:30:00', 'UTC'));
    config()->set('app.url', 'https://console.example.test');
});

afterEach(function () {
    Carbon::setTestNow();
});

function digestSource(string $key, string $name, bool $scheduled = true, ?Carbon $createdAt = null): MonitoredSource
{
    $source = MonitoredSource::create([
        'key' => $key,
        'name' => $name,
        'endpoint_url' => $scheduled ? 'https://plots.example.test/'.$key : null,
    ]);

    $source->created_at = $createdAt ?? now()->subDays(30);
    $source->save();

    return $source;
}

/**
 * @param  array<string, int>  $summary
 */
function digestRun(MonitoredSource $source, string $status = 'completed', array $summary = [], int $hoursAgo = 0, int $minutesAgo = 30): DatasetComparisonRun
{
    $snapshot = $status === 'failed' ? null : DatasetSnapshot::create(['source_id' => $source->id, 'payload' => []]);
    $startedAt = now()->subHours($hoursAgo)->subMinutes($minutesAgo);

    return DatasetComparisonRun::create([
        'source_id' => $source->id,
        'current_snapshot_id' => $snapshot?->id,
        'previous_snapshot_id' => null,
        'status' => $status,
        'summary' => $status === 'completed'
            ? array_merge(['added' => 0, 'removed' => 0, 'changed' => 0, 'unchanged' => 10], $summary)
            : null,
        'started_at' => $startedAt,
        'finished_at' => $startedAt->copy()->addSeconds(15),
    ]);
}

function digestIssue(DatasetComparisonRun $run, string $severity, string $type = 'test', string $message = 'Finding.', ?string $plotId = null, string $status = DatasetIssue::STATUS_OPEN, array $context = []): DatasetIssue
{
    return DatasetIssue::create([
        'monitored_source_id' => $run->source_id,
        'dataset_snapshot_id' => $run->current_snapshot_id,
        'dataset_comparison_run_id' => $run->id,
        'entity_type' => $plotId !== null ? 'plot' : null,
        'entity_id' => $plotId,
        'issue_type' => $type,
        'severity' => $severity,
        'status' => $status,
        'message' => $message,
        'context' => $context,
    ]);
}

function digestReport(): DailyMonitoringSummaryReport
{
    return app(DailyMonitoringSummaryBuilder::class)->buildReport(24);
}

function digestHtml(DailyMonitoringSummaryReport $report): string
{
    return view('emails.contextual-console.daily-summary-html', ['report' => $report])->render();
}

/**
 * @return list<string>
 */
function digestOrder(DailyMonitoringSummaryReport $report): array
{
    return array_map(fn (Section $s) => $s->name, $report->sources);
}

it('reports a healthy day as all clear with every site in the comparison', function () {
    digestRun(digestSource('ex:a', 'Example Homes'));
    digestRun(digestSource('ex:b', 'Sample Living'));

    $report = digestReport();
    $html = digestHtml($report);

    expect($report->subject())->toBe("\u{2705} Daily monitoring - All clear");
    expect($report->preheader())->toBe('All 2 sites checked with no issues or changes.');
    expect($report->headline())->toBe('All clear');
    expect(array_map(fn (Section $s) => $s->status, $report->sources))->toBe([Section::STATUS_HEALTHY, Section::STATUS_HEALTHY]);
    expect($html)->toContain('All clear');
    expect($html)->toContain('Example Homes');
    expect($html)->toContain('Sample Living');
    expect($html)->not->toContain('Needs attention');
    expect($html)->not->toContain('Information and changes');
    expect($report->toPlainText())->toStartWith('[OK] Daily monitoring - All clear');
});

it('selects the subject from the highest severity across the report', function (callable $seed, string $expected) {
    $seed();

    expect(digestReport()->subject())->toBe($expected);
})->with([
    'changes only' => [function () {
        digestRun(digestSource('ex:a', 'Example Homes'), 'completed', ['added' => 2]);
    }, "\u{1F535} Daily monitoring - Changes detected"],
    'information only' => [function () {
        digestIssue(digestRun(digestSource('ex:a', 'Example Homes'), 'completed', ['changed' => 1]), 'info', 'plot_price_changed', 'Plot price changed.', '1');
    }, "\u{1F535} Daily monitoring - Information only"],
    'one warning' => [function () {
        digestIssue(digestRun(digestSource('ex:a', 'Example Homes')), 'warning');
    }, "\u{26A0}\u{FE0F} Daily monitoring - 1 warning"],
    'three warnings across sites' => [function () {
        $run = digestRun(digestSource('ex:a', 'Example Homes'));
        digestIssue($run, 'warning');
        digestIssue($run, 'warning');
        digestIssue(digestRun(digestSource('ex:b', 'Sample Living')), 'warning');
        digestIssue(digestRun(digestSource('ex:c', 'Other Homes')), 'info');
    }, "\u{26A0}\u{FE0F} Daily monitoring - 3 warnings"],
    'two errors outrank warnings' => [function () {
        $run = digestRun(digestSource('ex:a', 'Example Homes'));
        digestIssue($run, 'error');
        digestIssue($run, 'warning');
        digestIssue(digestRun(digestSource('ex:b', 'Sample Living')), 'error');
    }, "\u{274C} Daily monitoring - 2 errors"],
]);

it('orders sites by operational priority with deterministic ties', function () {
    digestRun(digestSource('ex:healthy-b', 'Beta Healthy'));
    digestRun(digestSource('ex:healthy-a', 'alpha Healthy'));
    digestRun(digestSource('ex:changes', 'Changes Site'), 'completed', ['added' => 1]);
    digestIssue(digestRun(digestSource('ex:info', 'Info Site')), 'info');
    digestIssue(digestRun(digestSource('ex:warn', 'Warning Site')), 'warning');
    $errorsFew = digestRun(digestSource('ex:err-few', 'Errors Few'));
    digestIssue($errorsFew, 'error');
    $errorsMany = digestRun(digestSource('ex:err-many', 'Errors Many'));
    digestIssue($errorsMany, 'error');
    digestIssue($errorsMany, 'error');
    $failing = digestSource('ex:failing', 'Zulu Failing');
    digestIssue(digestRun($failing, 'failed'), 'error', SourceRunFailedIssueService::ISSUE_TYPE, 'Source run failed.');
    digestRun(digestSource('ex:missing', 'Missing Site'), 'completed', [], 48);

    $report = digestReport();

    expect(digestOrder($report))->toBe([
        'Zulu Failing',
        'Missing Site',
        'Errors Many',
        'Errors Few',
        'Warning Site',
        'Info Site',
        'Changes Site',
        'alpha Healthy',
        'Beta Healthy',
    ]);

    $plain = $report->toPlainText();
    $html = digestHtml($report);
    $previous = -1;
    foreach (digestOrder($report) as $name) {
        $position = strpos($html, $name);
        expect($position)->toBeGreaterThan($previous);
        $previous = $position;
        expect($plain)->toContain($name);
    }
});

it('flags a scheduled source with no run in the period so the email cannot read as all clear', function () {
    $missing = digestSource('ex:missing', 'Example Homes');
    digestRun($missing, 'completed', [], 50);
    digestRun(digestSource('ex:ok', 'Sample Living'));

    $report = digestReport();
    $html = digestHtml($report);

    expect($report->sources[0]->name)->toBe('Example Homes');
    expect($report->sources[0]->status)->toBe(Section::STATUS_MISSING);
    expect($report->subject())->toBe("\u{274C} Daily monitoring - 1 error");
    expect($report->preheader())->toBe('Example Homes: no monitoring run.');
    expect($report->sources[0]->statusDetail)->toBe('No monitoring run in the last 24 hours. Last run completed at 9 Dec 04:00.');
    expect($html)->toContain('No run');
    expect($html)->toContain('No monitoring run in the last 24 hours.');
});

it('reports missing coverage when no expected source ran at all', function () {
    digestSource('ex:a', 'Example Homes');
    digestSource('ex:b', 'Sample Living');

    $report = digestReport();

    expect($report->hasSources())->toBeTrue();
    expect($report->subject())->toBe("\u{274C} Daily monitoring - 2 errors");
    expect($report->sources[0]->statusDetail)->toBe('No monitoring run in the last 24 hours, and no runs recorded.');
});

it('does not raise false alarms for unscheduled sources or sources added during the period', function () {
    digestRun(digestSource('ex:ok', 'Sample Living'));
    digestSource('ex:manual', 'Manual Fixture Source', scheduled: false);
    digestSource('ex:new', 'Newbuild Estates', scheduled: true, createdAt: now()->subHours(2));

    $report = digestReport();

    expect(digestOrder($report))->toBe(['Newbuild Estates', 'Sample Living']);
    expect($report->sources[0]->status)->toBe(Section::STATUS_AWAITING_FIRST_RUN);
    expect($report->subject())->toBe("\u{1F535} Daily monitoring - Information only");
    expect($report->toPlainText())->not->toContain('Manual Fixture Source');
    expect($report->toPlainText())->toContain('Newbuild Estates: Added at 11 Dec 04:30; awaiting its first scheduled run.');
});

it('keeps a no-runs report out of the all clear state', function () {
    $report = digestReport();

    expect($report->hasSources())->toBeFalse();
    expect($report->subject())->toBe("\u{26A0}\u{FE0F} Daily monitoring - No monitoring runs");
    expect(digestHtml($report))->toContain('No monitoring runs found in the last 24 hour(s)');
});

it('keeps a current failure as an error even when its failure issue was ignored', function () {
    $source = digestSource('ex:a', 'Example Homes');
    digestIssue(digestRun($source, 'failed'), 'error', SourceRunFailedIssueService::ISSUE_TYPE, 'Source run failed.', null, DatasetIssue::STATUS_IGNORED, ['exception_message' => 'Timed out.']);

    $report = digestReport();
    $section = $report->sources[0];

    expect($section->status)->toBe(Section::STATUS_FAILING);
    expect($section->errorCount)->toBe(0);
    expect($section->errorFindingCount())->toBe(1);
    expect($section->failureReason)->toBe('Timed out.');
    expect($report->subject())->toBe("\u{274C} Daily monitoring - 1 error");
});

it('does not double count a failed run that has an active failure issue', function () {
    $source = digestSource('ex:a', 'Example Homes');
    digestIssue(digestRun($source, 'failed'), 'error', SourceRunFailedIssueService::ISSUE_TYPE, 'Source run failed.', null, DatasetIssue::STATUS_ACKNOWLEDGED);

    $report = digestReport();

    expect($report->sources[0]->errorCount)->toBe(1);
    expect($report->errorTotal())->toBe(1);
    expect($report->sources[0]->failureReason)->toBe('Source run failed.');
});

it('distinguishes a recovered failure and keeps superseded failure issues inactive', function () {
    $source = digestSource('ex:a', 'Example Homes');
    $failed = digestRun($source, 'failed', [], 2);
    digestIssue($failed, 'error', SourceRunFailedIssueService::ISSUE_TYPE, 'SUPERSEDED_FAILURE');
    $recovery = digestRun($source);
    app(SourceRunFailedIssueService::class)->resolveSupersededForSuccessfulRun($source, $recovery);

    $report = digestReport();
    $section = $report->sources[0];

    expect($section->status)->toBe(Section::STATUS_RECOVERED);
    expect($section->severity())->toBe(DailyMonitoringSummaryReport::SEVERITY_INFO);
    expect($section->errorFindingCount())->toBe(0);
    expect($report->toPlainText())->not->toContain('SUPERSEDED_FAILURE');
    expect($report->toPlainText())->not->toContain('NEEDS ATTENTION');
    expect(DatasetIssue::query()->where('message', 'SUPERSEDED_FAILURE')->value('status'))->toBe(DatasetIssue::STATUS_RESOLVED);
});

it('treats a run that did not finish as a warning', function () {
    digestRun(digestSource('ex:a', 'Example Homes'), 'running');

    $report = digestReport();

    expect($report->sources[0]->status)->toBe(Section::STATUS_INCOMPLETE);
    expect($report->subject())->toBe("\u{26A0}\u{FE0F} Daily monitoring - 1 warning");
    expect($report->toPlainText())->toContain('Latest run did not finish (status: running).');
});

it('counts acknowledged issues but not ignored or resolved ones', function () {
    $run = digestRun(digestSource('ex:a', 'Example Homes'));
    digestIssue($run, 'warning', 'test', 'Acknowledged warning.', '1', DatasetIssue::STATUS_ACKNOWLEDGED);
    digestIssue($run, 'error', 'test', 'Ignored error.', '2', DatasetIssue::STATUS_IGNORED);
    digestIssue($run, 'error', 'test', 'Resolved error.', '3', DatasetIssue::STATUS_RESOLVED);

    $report = digestReport();

    expect($report->sources[0]->status)->toBe(Section::STATUS_WARNINGS);
    expect($report->subject())->toBe("\u{26A0}\u{FE0F} Daily monitoring - 1 warning");
});

it('groups error findings with plot examples and a remaining count', function () {
    $run = digestRun(digestSource('ex:a', 'Example Homes'));
    foreach (['1042', '1043', '1050', '1051', '1052'] as $plot) {
        digestIssue($run, 'error', 'duplicate_value', 'Plot id is duplicated.', $plot);
    }

    $report = digestReport();
    $group = $report->sources[0]->groupsWithSeverity('error')[0];

    expect($group->count)->toBe(5);
    expect(array_map(fn ($e) => $e->label(), $group->examples))->toBe(['Plot 1042', 'Plot 1043', 'Plot 1050']);
    expect($group->remainingCount())->toBe(2);
    expect($report->toPlainText())->toContain('[error] Plot id is duplicated. (5): Plot 1042, Plot 1043, Plot 1050 and 2 more');
    expect(digestHtml($report))->toContain('and 2 more');
});

it('scales to many sites without hardcoding names or counts', function () {
    for ($i = 1; $i <= 14; $i++) {
        $run = digestRun(digestSource(sprintf('ex:s%02d', $i), sprintf('Site %02d', $i)), 'completed', ['changed' => $i % 3]);
        if ($i % 5 === 0) {
            digestIssue($run, 'warning');
        }
    }

    $report = digestReport();
    $html = digestHtml($report);

    expect($report->sources)->toHaveCount(14);
    expect(array_slice(digestOrder($report), 0, 2))->toBe(['Site 05', 'Site 10']);
    // Changes sites by change count, then name; healthy sites (no changes) last by name.
    expect(array_slice(digestOrder($report), 2))->toBe([
        'Site 02', 'Site 08', 'Site 11', 'Site 14',
        'Site 01', 'Site 04', 'Site 07', 'Site 13',
        'Site 03', 'Site 06', 'Site 09', 'Site 12',
    ]);
    expect($report->subject())->toBe("\u{26A0}\u{FE0F} Daily monitoring - 2 warnings");
    expect($report->preheader())->toBe('Site 05: 1 warning. Site 10: 1 warning.');
    expect(substr_count($html, 'Site '))->toBeGreaterThanOrEqual(14);
});

it('keeps subject, preheader, html and plain text consistent', function () {
    $failing = digestSource('ex:fail', 'Westfield Homes');
    digestIssue(digestRun($failing, 'failed'), 'error', SourceRunFailedIssueService::ISSUE_TYPE, 'Source run failed.', null, DatasetIssue::STATUS_OPEN, ['exception_message' => 'HTTP 503.']);
    $run = digestRun(digestSource('ex:err', 'Example Homes'), 'completed', ['changed' => 2]);
    digestIssue($run, 'error', 'duplicate_value', 'Plot id is duplicated.', '9');
    digestIssue($run, 'warning', 'missing_required_field', 'Required floor plan is missing.', '10');
    digestRun(digestSource('ex:ok', 'Sample Living'));

    $report = digestReport();
    $mail = new ContextualConsoleDailySummaryMail($report);
    $html = digestHtml($report);

    $mail->assertHasSubject("\u{274C} Daily monitoring - 2 errors");
    expect($report->preheader())->toBe('Westfield Homes: run failed. Example Homes: 1 error and 1 warning.');
    expect($html)->toContain(e($report->preheader()));
    expect($html)->toContain('2 errors need attention');
    expect($html)->toContain('3 sites: 1 failing, 1 with errors and 1 healthy. Also 1 warning.');
    expect($mail->summary)->toStartWith('[X] Daily monitoring - 2 errors');
    expect($mail->summary)->toContain('3 sites: 1 failing, 1 with errors and 1 healthy. Also 1 warning.');
    expect($mail->summary)->toContain('[X]  Westfield Homes - Run failed');
    expect($mail->summary)->toContain('[X]  Example Homes - 1 error and 1 warning');
    expect($mail->summary)->toContain('[OK] Sample Living - Healthy');
    expect($mail->summary)->toContain('Reason: HTTP 503.');
    expect($mail->summary)->toContain('WARNINGS');
});

it('reduces urls in failure reasons to their host so plain text stays url free', function () {
    $source = digestSource('ex:a', 'Example Homes');
    digestIssue(digestRun($source, 'failed'), 'error', SourceRunFailedIssueService::ISSUE_TYPE, 'Source run failed.', null, DatasetIssue::STATUS_OPEN, [
        'exception_message' => "HTTP request failed for https://plots.example.test/wp-json/hb/v1/plots?page=2&per_page=100 with status 503.\nRetry later at http://plots.example.test/status.",
    ]);

    $report = digestReport();
    $mail = new ContextualConsoleDailySummaryMail($report);

    expect($report->sources[0]->failureReason)->toBe('HTTP request failed for plots.example.test with status 503. Retry later at plots.example.test.');
    expect($mail->summary)->toContain('Reason: HTTP request failed for plots.example.test with status 503.');
    expect($mail->summary)->not->toContain('http');
    expect(digestHtml($report))->not->toContain('wp-json');
});

it('links counted findings to the run they were counted from', function () {
    $source = digestSource('ex:a', 'Example Homes');
    $periodRun = digestRun($source);
    digestIssue($periodRun, 'warning', 'test', 'Warning on the period run.', '1');

    // A later run that started before the period (out-of-order timestamps) becomes the overall latest.
    $laterRun = DatasetComparisonRun::create([
        'source_id' => $source->id,
        'current_snapshot_id' => null,
        'previous_snapshot_id' => null,
        'status' => 'completed',
        'summary' => ['added' => 0, 'removed' => 0, 'changed' => 0, 'unchanged' => 1],
        'started_at' => now()->subDays(3),
        'finished_at' => now()->subDays(3),
    ]);

    $report = digestReport();
    $section = $report->sources[0];
    $html = digestHtml($report);

    expect($section->findingsRunUrl())->toBe(route('sources.runs.show', [$source, $periodRun], absolute: true));
    expect($section->runShowUrl)->toBe(route('sources.runs.show', [$source, $laterRun], absolute: true));
    expect($html)->toContain('href="'.route('sources.runs.show', [$source, $periodRun], absolute: true).'"');
});

it('strips credentials, ports and query strings from failure reason urls', function (string $raw, string $expected) {
    $source = digestSource('ex:a', 'Example Homes');
    digestIssue(digestRun($source, 'failed'), 'error', SourceRunFailedIssueService::ISSUE_TYPE, 'Source run failed.', null, DatasetIssue::STATUS_OPEN, [
        'exception_message' => $raw,
    ]);

    $report = digestReport();

    expect($report->sources[0]->failureReason)->toBe($expected);
    expect($report->toPlainText())->not->toContain('demo');
})->with([
    'userinfo and port' => ['Request to https://demo:dummy@example.test:8443/api?token=demo failed.', 'Request to example.test failed.'],
    'ipv6 host' => ['Request to https://[::1]:8443/api?token=demo failed.', 'Request to [::1] failed.'],
]);
