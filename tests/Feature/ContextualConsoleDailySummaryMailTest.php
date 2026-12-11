<?php

use App\Core\Models\DatasetComparisonRun;
use App\Core\Models\DatasetIssue;
use App\Core\Models\DatasetSnapshot;
use App\Core\Models\MonitoredSource;
use App\Core\Services\SourceRunFailedIssueService;
use App\Domains\Housebuilder\Services\PlotDatasetChangeLogIssueCreator;
use App\Mail\ContextualConsoleDailySummaryMail;
use App\Support\DailyMonitoringSummaryBuilder;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function dailySummaryMailFromBuilder(): ContextualConsoleDailySummaryMail
{
    $report = app(DailyMonitoringSummaryBuilder::class)->buildReport(24);

    return new ContextualConsoleDailySummaryMail($report);
}

function dailySummaryHtml(ContextualConsoleDailySummaryMail $mail): string
{
    return view('emails.contextual-console.daily-summary-html', [
        'report' => $mail->report,
    ])->render();
}

/**
 * @param  array<string, int>  $summary
 */
function dailySummaryMailRun(MonitoredSource $source, string $status = 'completed', array $summary = ['added' => 0, 'removed' => 0, 'changed' => 0, 'unchanged' => 0]): DatasetComparisonRun
{
    $snapshot = $status === 'failed' ? null : DatasetSnapshot::create(['source_id' => $source->id, 'payload' => []]);

    return DatasetComparisonRun::create([
        'source_id' => $source->id,
        'current_snapshot_id' => $snapshot?->id,
        'previous_snapshot_id' => null,
        'status' => $status,
        'summary' => $status === 'completed' ? $summary : null,
        'started_at' => now()->subHour(),
        'finished_at' => now()->subHour()->addMinute(),
    ]);
}

function dailySummaryMailIssue(DatasetComparisonRun $run, string $severity, string $type, string $message, ?string $plotId = null, array $context = []): DatasetIssue
{
    return DatasetIssue::create([
        'monitored_source_id' => $run->source_id,
        'dataset_snapshot_id' => $run->current_snapshot_id,
        'dataset_comparison_run_id' => $run->id,
        'entity_type' => $plotId !== null ? 'plot' : null,
        'entity_id' => $plotId,
        'issue_type' => $type,
        'severity' => $severity,
        'message' => $message,
        'context' => $context,
    ]);
}

it('renders html and plain text parts from the structured report', function () {
    $source = MonitoredSource::create(['key' => 'hb:mail-html', 'name' => 'HTML Mail Source']);
    dailySummaryMailRun($source, 'completed', ['added' => 1, 'removed' => 0, 'changed' => 0, 'unchanged' => 0]);

    $mail = dailySummaryMailFromBuilder();
    $html = dailySummaryHtml($mail);

    $mail->assertHasSubject("\u{1F535} Daily monitoring - Changes detected");
    $mail->assertSeeInText('Daily monitoring summary');
    $mail->assertSeeInText('HTML Mail Source');

    expect($html)->toContain('CONTEXTUAL CONSOLE');
    expect($html)->toContain('Daily monitoring summary');
    expect($html)->toContain('HTML Mail Source');
    expect($html)->toContain('Changes detected - no issues found');
    expect($mail->summary)->toContain('[i] Daily monitoring - Changes detected');
    expect($mail->summary)->toContain('HTML Mail Source - 1 plot change');
});

it('uses the source display label in the email and plain text without technical source keys', function () {
    $source = MonitoredSource::create([
        'key' => 'example:housebuilder',
        'name' => 'Example Homes Housebuilder',
        'display_name' => 'Example Homes',
    ]);
    dailySummaryMailRun($source);

    $mail = dailySummaryMailFromBuilder();
    $html = dailySummaryHtml($mail);

    $mail->assertSeeInText('Example Homes');
    $mail->assertDontSeeInText('Example Homes Housebuilder');
    $mail->assertDontSeeInText('example:housebuilder');
    expect($html)->toContain('Example Homes');
    expect($html)->not->toContain('Example Homes Housebuilder');
    expect($html)->not->toContain('example:housebuilder');
});

it('summarises routine price and status changes instead of listing each one', function () {
    $source = MonitoredSource::create(['key' => 'hb:mail-change', 'name' => 'Change Mail Source']);
    $run = dailySummaryMailRun($source, 'completed', ['added' => 0, 'removed' => 0, 'changed' => 3, 'unchanged' => 0]);

    dailySummaryMailIssue($run, 'info', PlotDatasetChangeLogIssueCreator::ISSUE_TYPE_PLOT_STATUS_CHANGED, 'Plot status changed.', '7', ['field' => 'status', 'old_value' => 'available', 'new_value' => 'reserved']);
    dailySummaryMailIssue($run, 'info', PlotDatasetChangeLogIssueCreator::ISSUE_TYPE_PLOT_PRICE_CHANGED, 'Plot price changed.', '8', ['field' => 'price', 'old_value' => '100000', 'new_value' => '110000']);
    dailySummaryMailIssue($run, 'info', PlotDatasetChangeLogIssueCreator::ISSUE_TYPE_PLOT_PRICE_CHANGED, 'Plot price changed.', '9', ['field' => 'price', 'old_value' => '200000', 'new_value' => '210000']);

    $mail = dailySummaryMailFromBuilder();
    $html = dailySummaryHtml($mail);

    $mail->assertHasSubject("\u{1F535} Daily monitoring - Information only");
    $mail->assertSeeInText('Change Mail Source: 2 price changes and 1 status change. Plots: 3 changed.');
    $mail->assertDontSeeInText('available -> reserved');
    expect($html)->toContain('2 price changes and 1 status change. Plots: 3 changed.');
    expect($html)->toContain('Information and changes');
    expect($html)->not->toContain('available -&gt; reserved');
    expect($html)->not->toContain('100000 -&gt; 110000');
});

it('renders one comparable site row with labelled counts and no zero-filled grids', function () {
    $source = MonitoredSource::create(['key' => 'hb:mail-grids', 'name' => 'Grid Mail Source']);
    dailySummaryMailRun($source, 'completed', ['added' => 2, 'removed' => 1, 'changed' => 3, 'unchanged' => 4]);

    $html = dailySummaryHtml(dailySummaryMailFromBuilder());

    expect($html)->toContain('>Site</th>');
    expect($html)->toContain('>Errors</th>');
    expect($html)->toContain('>Warnings</th>');
    expect($html)->toContain('>Info</th>');
    expect($html)->toContain('>Changes</th>');
    expect($html)->not->toContain('>Unchanged</th>');
    expect($html)->not->toContain('>Total active issues</th>');
    expect($html)->not->toContain('Source key');
    expect($html)->toContain('Plots: 2 added, 1 removed and 3 changed.');
});

it('represents recovered failures distinctly from current failures', function () {
    Carbon::setTestNow(Carbon::parse('2026-05-14 12:00:00', 'UTC'));

    try {
        $source = MonitoredSource::create(['key' => 'hb:mail-recovered', 'name' => 'Recovered Mail Source']);

        DatasetComparisonRun::create([
            'source_id' => $source->id,
            'status' => 'failed',
            'current_snapshot_id' => null,
            'previous_snapshot_id' => null,
            'summary' => null,
            'started_at' => Carbon::parse('2026-05-14 10:00:00', 'UTC'),
            'finished_at' => Carbon::parse('2026-05-14 10:05:00', 'UTC'),
        ]);

        DatasetComparisonRun::create([
            'source_id' => $source->id,
            'status' => 'completed',
            'current_snapshot_id' => null,
            'previous_snapshot_id' => null,
            'summary' => ['added' => 0, 'removed' => 0, 'changed' => 0, 'unchanged' => 1],
            'started_at' => Carbon::parse('2026-05-14 11:00:00', 'UTC'),
            'finished_at' => Carbon::parse('2026-05-14 11:05:00', 'UTC'),
        ]);

        $mail = dailySummaryMailFromBuilder();
        $html = dailySummaryHtml($mail);

        $mail->assertHasSubject("\u{1F535} Daily monitoring - Information only");
        $mail->assertSeeInText('Recovered: 1 run failed in this period, then the latest run completed at 14 May 12:05.');
        expect($html)->toContain('Recovered');
        expect($html)->toContain('1 run failed in this period, then the latest run completed at 14 May 12:05.');
        expect($html)->not->toContain('Needs attention');
        expect($html)->not->toContain('Run failed');
    } finally {
        Carbon::setTestNow();
    }
});

it('gives a current failed run a prominent error with its reason and investigation links', function () {
    config()->set('app.url', 'https://console.example.test');

    $source = MonitoredSource::create(['key' => 'hb:mail-current-fail', 'name' => 'Current Fail Mail Source']);

    DatasetComparisonRun::create([
        'source_id' => $source->id,
        'status' => 'completed',
        'current_snapshot_id' => null,
        'previous_snapshot_id' => null,
        'summary' => null,
        'started_at' => now()->subDays(2),
        'finished_at' => now()->subDays(2),
    ]);

    $failedRun = dailySummaryMailRun($source, 'failed');

    $issue = dailySummaryMailIssue($failedRun, 'error', SourceRunFailedIssueService::ISSUE_TYPE, 'Source run failed for hb:mail-current-fail.', null, [
        'exception_message' => 'Plots feed returned HTTP 503.',
    ]);

    $mail = dailySummaryMailFromBuilder();
    $html = dailySummaryHtml($mail);

    $mail->assertHasSubject("\u{274C} Daily monitoring - 1 error");
    $mail->assertSeeInText('[X]  Current Fail Mail Source - Run failed');
    $mail->assertSeeInText('Reason: Plots feed returned HTTP 503.');
    expect($html)->toContain('1 error needs attention');
    expect($html)->toContain('Needs attention');
    expect($html)->toContain('Run failed');
    expect($html)->toContain('and has not recovered.');
    expect($html)->toContain('Plots feed returned HTTP 503.');
    expect($html)->toContain('href="'.route('issues.show', $issue, absolute: true).'"');
    expect($html)->toContain('href="'.route('sources.runs.show', [$source, $failedRun], absolute: true).'"');
    expect($html)->toContain('View failure');
});

it('does not introduce mojibake or smart punctuation in rendered mail', function () {
    $source = MonitoredSource::create(['key' => 'hb:mail-ascii', 'name' => 'ASCII Mail Source']);
    $run = dailySummaryMailRun($source, 'completed', ['added' => 0, 'removed' => 0, 'changed' => 1, 'unchanged' => 0]);

    dailySummaryMailIssue($run, 'info', PlotDatasetChangeLogIssueCreator::ISSUE_TYPE_PLOT_STATUS_CHANGED, 'Plot status changed.', '1', ['field' => 'status', 'old_value' => 'a', 'new_value' => 'b']);
    dailySummaryMailIssue($run, 'error', 'duplicate_value', 'Plot id is duplicated.', '2');
    dailySummaryMailIssue($run, 'warning', 'invalid_value', 'Plot status is invalid.', '3');

    $mail = dailySummaryMailFromBuilder();
    $html = dailySummaryHtml($mail);

    $badPattern = '/ÔÇö|ÔåÆ|├ö|┬À|—|→|“|”|‘|’/u';

    expect($html)->not->toMatch($badPattern);
    expect($mail->summary)->not->toMatch($badPattern);
    expect($mail->report->subject())->not->toMatch($badPattern);
    expect($mail->report->preheader())->not->toMatch($badPattern);
    expect(mb_check_encoding($mail->summary, 'ASCII'))->toBeTrue();
});

it('includes a distinct html body via the mailable content definition', function () {
    $source = MonitoredSource::create(['key' => 'hb:mail-parts', 'name' => 'Parts Mail Source']);
    dailySummaryMailRun($source);

    $mail = dailySummaryMailFromBuilder();
    $content = $mail->content();

    expect($content->html)->toBe('emails.contextual-console.daily-summary-html');
    expect($content->text)->toBeNull();
    expect(dailySummaryHtml($mail))->toContain('<!DOCTYPE html>');
});

it('includes absolute console links for sources, runs, issues and changes in html', function () {
    config()->set('app.url', 'https://console.example.test');

    $source = MonitoredSource::create(['key' => 'hb:mail-links', 'name' => 'Link Mail Source']);
    $run = dailySummaryMailRun($source, 'completed', ['added' => 0, 'removed' => 0, 'changed' => 1, 'unchanged' => 0]);
    $issue = dailySummaryMailIssue($run, 'error', 'duplicate_value', 'Plot id is duplicated.', '1042');

    $html = dailySummaryHtml(dailySummaryMailFromBuilder());

    expect($html)->toContain('href="'.route('sources.show', $source, absolute: true).'"');
    expect($html)->toContain('href="'.route('sources.runs.show', [$source, $run], absolute: true).'"');
    expect($html)->toContain('href="'.route('issues.show', $issue, absolute: true).'"');
    expect($html)->toContain('href="'.e(route('changes.index', ['source' => $source->id, 'date_from' => now()->subDay()->toDateString()], absolute: true)).'"');
    expect($html)->toContain('href="'.route('dashboard.index', absolute: true).'"');
    expect($html)->toContain('href="'.e(route('issues.index', ['issue_status' => 'active'], absolute: true)).'"');
    expect($html)->toContain('Plot 1042');
    expect($html)->toContain('View run');
});

it('does not add issue or run urls to plain text output', function () {
    config()->set('app.url', 'https://console.example.test');

    $source = MonitoredSource::create(['key' => 'hb:mail-plain-links', 'name' => 'Plain Link Source']);
    $run = dailySummaryMailRun($source, 'completed', ['added' => 0, 'removed' => 0, 'changed' => 1, 'unchanged' => 0]);
    dailySummaryMailIssue($run, 'error', 'duplicate_value', 'Plot id is duplicated.', '1042');

    $mail = dailySummaryMailFromBuilder();

    $mail->assertSeeInText('[error] Plot id is duplicated. (1): Plot 1042');
    expect($mail->summary)->not->toContain('https://console.example.test');
});

it('renders the generated summary verbatim as the plain text body', function () {
    $source = MonitoredSource::create(['key' => 'hb:mail-plain', 'name' => 'Plain Body Source']);
    $run = dailySummaryMailRun($source, 'completed', ['added' => 0, 'removed' => 0, 'changed' => 1, 'unchanged' => 0]);
    dailySummaryMailIssue($run, 'info', PlotDatasetChangeLogIssueCreator::ISSUE_TYPE_PLOT_STATUS_CHANGED, 'Plot status changed.', '1', ['field' => 'status', 'old_value' => 'available', 'new_value' => 'reserved']);

    $mail = dailySummaryMailFromBuilder();

    $mail->assertSeeInText('Daily monitoring summary');
    $mail->assertSeeInText('Plain Body Source');
    $mail->assertSeeInText('Plain Body Source: 1 status change. Plots: 1 changed.');
    $mail->assertDontSeeInText('&gt;');
    $mail->assertDontSeeInText('&amp;');
});
