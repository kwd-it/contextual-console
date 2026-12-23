<?php

use App\Core\Models\DatasetComparisonRun;
use App\Core\Models\DatasetIssue;
use App\Core\Models\MonitoredSource;
use App\Domains\Housebuilder\Services\PlotDatasetIssueDetector;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

uses(RefreshDatabase::class);

it('runs sources that have endpoint_url set', function () {
    Http::fake([
        'https://example.test/plots-a' => Http::response([['id' => 1, 'price' => 100_000, 'status' => 'available']], 200),
        'https://example.test/plots-b' => Http::response([['id' => 2, 'price' => 200_000, 'status' => 'available']], 200),
    ]);

    $a = MonitoredSource::create([
        'key' => 'hb:http-a',
        'name' => 'HTTP A',
        'endpoint_url' => 'https://example.test/plots-a',
    ]);

    $b = MonitoredSource::create([
        'key' => 'hb:http-b',
        'name' => 'HTTP B',
        'endpoint_url' => 'https://example.test/plots-b',
    ]);

    $this->artisan('contextual-console:run-scheduled-sources')
        ->expectsOutputToContain('Running 2 monitored HTTP plot source(s)...')
        ->expectsOutputToContain("source={$a->key}")
        ->expectsOutputToContain("source={$b->key}")
        ->assertExitCode(0);

    expect(DatasetComparisonRun::query()->where('source_id', $a->id)->count())->toBe(1)
        ->and(DatasetComparisonRun::query()->where('source_id', $b->id)->count())->toBe(1);
});

it('skips sources without endpoint_url', function () {
    Http::fake([
        'https://example.test/plots-only' => Http::response([['id' => 1, 'price' => 100_000, 'status' => 'available']], 200),
    ]);

    $eligible = MonitoredSource::create([
        'key' => 'hb:http-eligible',
        'name' => 'Eligible',
        'endpoint_url' => 'https://example.test/plots-only',
    ]);

    $ineligible = MonitoredSource::create([
        'key' => 'hb:http-ineligible',
        'name' => 'Ineligible',
        'endpoint_url' => null,
    ]);

    $this->artisan('contextual-console:run-scheduled-sources')
        ->expectsOutputToContain("source={$eligible->key}")
        ->doesntExpectOutputToContain("source={$ineligible->key}")
        ->assertExitCode(0);

    expect(DatasetComparisonRun::query()->where('source_id', $eligible->id)->count())->toBe(1)
        ->and(DatasetComparisonRun::query()->where('source_id', $ineligible->id)->count())->toBe(0);
});

it('exits successfully when there are no eligible sources', function () {
    Http::fake();

    MonitoredSource::create([
        'key' => 'hb:no-endpoint',
        'name' => 'No Endpoint',
        'endpoint_url' => null,
    ]);

    $this->artisan('contextual-console:run-scheduled-sources')
        ->expectsOutputToContain('No eligible monitored HTTP plot sources found')
        ->assertExitCode(0);

    expect(DatasetComparisonRun::count())->toBe(0);
});

it('records a failed run and issue when a scheduled source fails, and continues running other sources', function () {
    Http::fake([
        'https://example.test/plots-fail' => Http::response([], 500),
        'https://example.test/plots-ok' => Http::response([['id' => 2, 'price' => 200_000, 'status' => 'available']], 200),
    ]);

    $fail = MonitoredSource::create([
        'key' => 'hb:http-fail',
        'name' => 'HTTP Fail',
        'endpoint_url' => 'https://example.test/plots-fail',
    ]);

    $ok = MonitoredSource::create([
        'key' => 'hb:http-ok',
        'name' => 'HTTP OK',
        'endpoint_url' => 'https://example.test/plots-ok',
    ]);

    $this->artisan('contextual-console:run-scheduled-sources')
        ->expectsOutputToContain('Running 2 monitored HTTP plot source(s)...')
        ->expectsOutputToContain("source={$fail->key}")
        ->expectsOutputToContain("source={$ok->key}")
        ->assertExitCode(1);

    expect(DatasetComparisonRun::query()->where('source_id', $fail->id)->count())->toBe(1)
        ->and(DatasetComparisonRun::query()->where('source_id', $ok->id)->count())->toBe(1);

    $failedRun = DatasetComparisonRun::query()->where('source_id', $fail->id)->firstOrFail();
    expect($failedRun->status)->toBe('failed')
        ->and($failedRun->current_snapshot_id)->toBeNull()
        ->and($failedRun->summary)->toBeNull()
        ->and($failedRun->started_at)->not->toBeNull()
        ->and($failedRun->finished_at)->not->toBeNull();

    $issue = DatasetIssue::query()->where('dataset_comparison_run_id', $failedRun->id)->firstOrFail();
    expect($issue->severity)->toBe('error')
        ->and($issue->issue_type)->toBe('source_run_failed')
        ->and($issue->monitored_source_id)->toBe($fail->id)
        ->and($issue->dataset_snapshot_id)->toBeNull()
        ->and($issue->context)->toMatchArray([
            'exception_message' => $issue->context['exception_message'] ?? null,
        ])
        ->and((string) ($issue->context['exception_message'] ?? ''))->toContain('HTTP request failed');

    $okRun = DatasetComparisonRun::query()->where('source_id', $ok->id)->firstOrFail();
    expect($okRun->status)->not->toBe('failed')
        ->and($okRun->current_snapshot_id)->not->toBeNull();
});

it('records an unreachable source as failed after one retry and still runs the sources after it', function () {
    Sleep::fake();
    $attempts = 0;

    Http::fake(function (Request $request) use (&$attempts) {
        if (str_contains($request->url(), 'plots-timeout')) {
            $attempts++;

            throw new ConnectionException('cURL error 28: Operation timed out after 10003 milliseconds with 0 bytes received (see https://curl.se/libcurl/c/libcurl-errors.html) for '.$request->url());
        }

        return Http::response([['id' => 2, 'price' => 200_000, 'status' => 'available']], 200);
    });

    $unreachable = MonitoredSource::create([
        'key' => 'hb:http-timeout',
        'name' => 'HTTP Timeout',
        'endpoint_url' => 'https://example.test/plots-timeout',
    ]);

    $ok = MonitoredSource::create([
        'key' => 'hb:http-ok',
        'name' => 'HTTP OK',
        'endpoint_url' => 'https://example.test/plots-ok',
    ]);

    $this->artisan('contextual-console:run-scheduled-sources')
        ->expectsOutputToContain("source={$unreachable->key}")
        ->expectsOutputToContain("source={$ok->key}")
        ->assertExitCode(1);

    expect($attempts)->toBe(2);
    Sleep::assertSleptTimes(1);

    $failedRun = DatasetComparisonRun::query()->where('source_id', $unreachable->id)->sole();
    expect($failedRun->status)->toBe('failed')
        ->and($failedRun->current_snapshot_id)->toBeNull();

    $issue = DatasetIssue::query()->where('dataset_comparison_run_id', $failedRun->id)->sole();
    expect($issue->issue_type)->toBe('source_run_failed')
        ->and($issue->severity)->toBe('error')
        ->and($issue->context['exception_message'])->toBe(
            'HTTP request failed for https://example.test/plots-timeout: no response after 2 attempts (cURL error 28: Operation timed out after 10003 milliseconds with 0 bytes received).',
        );

    expect(DatasetComparisonRun::query()->where('source_id', $ok->id)->sole()->status)->toBe('baseline');
});

it('completes a source whose endpoint responds on the retry', function () {
    Sleep::fake();
    $attempts = 0;

    Http::fake(function () use (&$attempts) {
        if (++$attempts === 1) {
            throw new ConnectionException('cURL error 28: Operation timed out');
        }

        return Http::response([['id' => 1, 'price' => 100_000, 'status' => 'available']], 200);
    });

    MonitoredSource::create([
        'key' => 'hb:http-slow-once',
        'name' => 'HTTP Slow Once',
        'endpoint_url' => 'https://example.test/plots-slow-once',
    ]);

    $this->artisan('contextual-console:run-scheduled-sources')->assertExitCode(0);

    expect($attempts)->toBe(2)
        ->and(DatasetComparisonRun::query()->sole()->status)->toBe('baseline')
        ->and(DatasetIssue::query()->where('issue_type', 'source_run_failed')->count())->toBe(0);
});

it('does not retry HTTP error responses', function () {
    Sleep::fake();
    Http::fake(['https://example.test/plots-fail' => Http::response([], 503)]);

    MonitoredSource::create([
        'key' => 'hb:http-fail',
        'name' => 'HTTP Fail',
        'endpoint_url' => 'https://example.test/plots-fail',
    ]);

    $this->artisan('contextual-console:run-scheduled-sources')->assertExitCode(1);

    Http::assertSentCount(1);
    Sleep::assertNeverSlept();
    expect(DatasetIssue::query()->sole()->context['exception_message'])->toContain('with status 503');
});

it('records and reports an unexpected error in one source and still runs the sources after it', function () {
    Exceptions::fake();
    Http::fake([
        'https://example.test/plots-broken' => Http::response([['id' => 'broken']], 200),
        'https://example.test/plots-ok' => Http::response([['id' => 'fine']], 200),
    ]);

    $this->mock(PlotDatasetIssueDetector::class)
        ->shouldReceive('detect')
        ->andReturnUsing(fn (array $payload) => $payload[0]['id'] === 'broken' ? throw new TypeError('Unexpected value') : []);

    $broken = MonitoredSource::create([
        'key' => 'hb:http-broken',
        'name' => 'HTTP Broken',
        'endpoint_url' => 'https://example.test/plots-broken',
    ]);

    $ok = MonitoredSource::create([
        'key' => 'hb:http-ok',
        'name' => 'HTTP OK',
        'endpoint_url' => 'https://example.test/plots-ok',
    ]);

    $this->artisan('contextual-console:run-scheduled-sources')->assertExitCode(1);

    Exceptions::assertReported(TypeError::class);
    $latest = DatasetComparisonRun::query()->where('source_id', $broken->id)->latest('id')->firstOrFail();
    expect($latest->status)->toBe('failed')
        ->and(DatasetIssue::query()->where('dataset_comparison_run_id', $latest->id)->sole()->issue_type)->toBe('source_run_failed')
        ->and(DatasetComparisonRun::query()->where('source_id', $ok->id)->sole()->status)->toBe('baseline');
});

it('still runs the sources after one whose failure could not be recorded', function () {
    Exceptions::fake();
    Http::fake([
        'https://example.test/plots-fail' => Http::response([], 500),
        'https://example.test/plots-ok' => Http::response([['id' => 2]], 200),
    ]);

    $fail = MonitoredSource::create([
        'key' => 'hb:http-fail',
        'name' => 'HTTP Fail',
        'endpoint_url' => 'https://example.test/plots-fail',
    ]);

    $ok = MonitoredSource::create([
        'key' => 'hb:http-ok',
        'name' => 'HTTP OK',
        'endpoint_url' => 'https://example.test/plots-ok',
    ]);

    DatasetComparisonRun::creating(function (DatasetComparisonRun $run) use ($fail) {
        if ($run->source_id === $fail->id) {
            throw new RuntimeException('database is locked');
        }
    });

    $this->artisan('contextual-console:run-scheduled-sources')
        ->expectsOutputToContain("source={$fail->key} status=failed (run not recorded; see the application log)")
        ->assertExitCode(1);

    Exceptions::assertReported(fn (RuntimeException $e) => $e->getMessage() === 'database is locked');
    expect(DatasetComparisonRun::query()->where('source_id', $ok->id)->sole()->status)->toBe('baseline');
});
