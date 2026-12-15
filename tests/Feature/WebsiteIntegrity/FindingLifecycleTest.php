<?php

use App\Core\Models\WebsiteFinding;
use App\Core\Models\WebsiteFindingObservation;
use App\Core\Models\WebsiteInspectionRun;
use App\Core\Services\WebsiteIntegrity\RenderedPage;
use App\Domains\Housebuilder\WebsiteIntegrity\HousebuilderDevelopmentCheckSuite as Checks;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Sleep;
use Tests\Support\WebsiteIntegrity\Scenario;

uses(RefreshDatabase::class);

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-12-15 06:10:00', 'UTC'));
    Sleep::fake();
    config()->set('website_integrity.enabled', true);

    $this->source = Scenario::source();
    Scenario::snapshot($this->source, [Scenario::plot('101', 'Meadow View', 'available', 410000)]);
    $this->monitor = Scenario::monitor($this->source, Scenario::config([
        Scenario::development('meadow-view', 'Meadow View'),
        Scenario::development('orchard-rise', 'Orchard Rise', ['feed_labels' => []]),
    ], ['starting_price' => ['calculation' => 'none']]));
    $this->renderer = Scenario::renderer();
    $this->setPrice = function (int|string|null $structured, string $visible = 'From £410,000', string $key = 'meadow-view') {
        $this->renderer->set($key, Scenario::page($key,
            [Scenario::entity($key, $key === 'meadow-view' ? 'Meadow View' : 'Orchard Rise', $structured, 'ZZ1 1AA')],
            null,
            Scenario::visible($visible, '1 Example Lane, ZZ1 1AA'),
        ));
    };
    ($this->setPrice)(410000, 'From £410,000', 'orchard-rise');
    $this->priceFinding = fn () => Scenario::finding($this->source, 'meadow-view', Checks::RULE_PRICE_STRUCTURED);
});

afterEach(function () {
    Carbon::setTestNow();
});

function wiNextDay(): void
{
    Carbon::setTestNow(now()->addDay());
}

it('keeps one finding per development and check across repeated runs', function () {
    ($this->setPrice)(355000);

    Scenario::inspect($this->monitor);
    wiNextDay();
    Scenario::inspect($this->monitor);
    wiNextDay();
    Scenario::inspect($this->monitor);

    expect(WebsiteFinding::count())->toBe(1)
        ->and(($this->priceFinding)()->observation_count)->toBe(4)
        ->and(($this->priceFinding)()->state)->toBe(WebsiteFinding::STATE_ACTIVE)
        ->and(($this->priceFinding)()->first_run_id)->toBe(WebsiteInspectionRun::min('id'));
});

it('records a first sighting that does not repeat as transient and never confirms it', function () {
    $this->renderer->set('meadow-view', fn (int $attempt) => Scenario::page('meadow-view',
        [Scenario::entity('meadow-view', 'Meadow View', $attempt === 1 ? 355000 : 410000, 'ZZ1 1AA')],
        null,
        Scenario::visible('From £410,000', '1 Example Lane, ZZ1 1AA'),
    ));

    Scenario::inspect($this->monitor);

    expect(($this->priceFinding)()->state)->toBe(WebsiteFinding::STATE_TRANSIENT)
        ->and(($this->priceFinding)()->confirmed_at)->toBeNull()
        ->and(WebsiteFinding::query()->reportable()->count())->toBe(0);
});

it('does not confirm a finding when verification is skipped, then confirms it on the next run', function () {
    ($this->setPrice)(355000);

    Scenario::inspect($this->monitor, ['recheck' => false]);
    expect(($this->priceFinding)()->state)->toBe(WebsiteFinding::STATE_UNVERIFIED);

    wiNextDay();
    Scenario::inspect($this->monitor, ['recheck' => false]);
    expect(($this->priceFinding)()->state)->toBe(WebsiteFinding::STATE_ACTIVE);
});

it('verifies recovery with a second pass and records a later recurrence', function () {
    ($this->setPrice)(355000);
    Scenario::inspect($this->monitor);
    ($this->priceFinding)()->update(['review_status' => WebsiteFinding::REVIEW_ACKNOWLEDGED, 'review_note' => 'Fix scheduled.']);

    wiNextDay();
    ($this->setPrice)(410000);
    Scenario::inspect($this->monitor);

    $finding = ($this->priceFinding)();
    expect($finding->state)->toBe(WebsiteFinding::STATE_RESOLVED)
        ->and($finding->resolved_at)->not->toBeNull()
        ->and($finding->observations()->pluck('transition')->filter()->values()->all())
        ->toBe(['detected', 'confirmed', 'recovering', 'resolved']);

    wiNextDay();
    ($this->setPrice)(360000);
    Scenario::inspect($this->monitor);

    $finding = ($this->priceFinding)();
    expect($finding->state)->toBe(WebsiteFinding::STATE_ACTIVE)
        ->and($finding->recurrence_count)->toBe(1)
        ->and($finding->review_status)->toBe(WebsiteFinding::REVIEW_OPEN)
        ->and($finding->review_note)->toContain('Reopened automatically')
        ->and($finding->observed_value)->toBe('GBP 360,000')
        ->and(WebsiteFinding::count())->toBe(1);
});

it('never resolves findings when pages cannot be inspected', function () {
    ($this->setPrice)(355000);
    Scenario::inspect($this->monitor);

    wiNextDay();
    $this->renderer->set('meadow-view', RenderedPage::failed('meadow-view', 'https://homes.example.test/developments/meadow-view/', 'http_error', 'HTTP 503'));
    $this->renderer->set('orchard-rise', RenderedPage::failed('orchard-rise', 'https://homes.example.test/developments/orchard-rise/', 'navigation_timeout', 'Timed out'));
    $run = Scenario::inspect($this->monitor);

    expect($run->status)->toBe(WebsiteInspectionRun::STATUS_FAILED)
        ->and(($this->priceFinding)()->state)->toBe(WebsiteFinding::STATE_ACTIVE)
        ->and(($this->priceFinding)()->pass_streak)->toBe(0);

    wiNextDay();
    $this->renderer->pages = [];
    $this->renderer->batchError = 'launch_failed: browser executable not found';
    $run = Scenario::inspect($this->monitor);

    expect($run->status)->toBe(WebsiteInspectionRun::STATUS_FAILED)
        ->and($run->error_message)->toContain('browser executable not found')
        ->and(($this->priceFinding)()->state)->toBe(WebsiteFinding::STATE_ACTIVE);
});

it('marks a run partial when some pages fail and leaves their findings unchanged', function () {
    ($this->setPrice)(355000);
    Scenario::inspect($this->monitor);

    wiNextDay();
    $this->renderer->set('meadow-view', RenderedPage::failed('meadow-view', 'https://homes.example.test/developments/meadow-view/', 'http_error', 'HTTP 500'));
    $run = Scenario::inspect($this->monitor);

    expect($run->status)->toBe(WebsiteInspectionRun::STATUS_PARTIAL)
        ->and($run->pages_failed)->toBe(1)
        ->and($run->summary['coverage']['pages_failed'])->toBe(1)
        ->and(($this->priceFinding)()->state)->toBe(WebsiteFinding::STATE_ACTIVE);
});

it('keeps review decisions until the finding materially changes', function (string $review) {
    ($this->setPrice)(355000);
    Scenario::inspect($this->monitor);
    ($this->priceFinding)()->update(['review_status' => $review]);

    wiNextDay();
    Scenario::inspect($this->monitor);
    expect(($this->priceFinding)()->review_status)->toBe($review)
        ->and(WebsiteFinding::query()->reportable()->count())->toBe(0);

    wiNextDay();
    ($this->setPrice)(350000);
    Scenario::inspect($this->monitor);

    $finding = ($this->priceFinding)();
    expect($finding->review_status)->toBe(WebsiteFinding::REVIEW_OPEN)
        ->and($finding->change_count)->toBe(1)
        ->and($finding->materially_changed_at)->not->toBeNull()
        ->and(WebsiteFinding::query()->reportable()->count())->toBe(1);
})->with([WebsiteFinding::REVIEW_ACKNOWLEDGED, WebsiteFinding::REVIEW_SUPPRESSED]);

it('applies intentional exceptions with a reason, pinned values and an expiry', function () {
    $config = $this->monitor->config;
    $config['exceptions'] = [[
        'development' => 'meadow-view',
        'rule' => Checks::RULE_PRICE_STRUCTURED,
        'reason' => 'Structured data shows the price including an incentive.',
        'observed' => '355000',
        'until' => '2026-12-31',
    ]];
    $this->monitor->update(['config' => $config]);
    ($this->setPrice)(355000);

    Scenario::inspect($this->monitor);
    $finding = ($this->priceFinding)();
    expect($finding->excepted)->toBeTrue()
        ->and($finding->exception_reason)->toContain('incentive')
        ->and(WebsiteFinding::query()->reportable()->count())->toBe(0);

    // A different value is not covered by the pinned exception.
    wiNextDay();
    ($this->setPrice)(340000);
    Scenario::inspect($this->monitor);
    expect(($this->priceFinding)()->excepted)->toBeFalse();

    // Expired exceptions stop applying.
    ($this->setPrice)(355000);
    Carbon::setTestNow(Carbon::parse('2027-01-02 06:10:00', 'UTC'));
    Scenario::inspect($this->monitor);
    expect(($this->priceFinding)()->excepted)->toBeFalse();
});

it('marks a first-run finding as baseline and later findings as new', function () {
    ($this->setPrice)(355000);
    Scenario::inspect($this->monitor);
    expect(($this->priceFinding)()->is_baseline)->toBeTrue();

    wiNextDay();
    ($this->setPrice)(300000, 'From £410,000', 'orchard-rise');
    Scenario::inspect($this->monitor);

    expect(Scenario::finding($this->source, 'orchard-rise', Checks::RULE_PRICE_STRUCTURED)->is_baseline)->toBeFalse();
});

it('retires findings whose page is removed from the configuration', function () {
    ($this->setPrice)(355000);
    Scenario::inspect($this->monitor);

    $config = $this->monitor->config;
    $config['developments'] = [$config['developments'][1]];
    $this->monitor->update(['config' => $config]);
    wiNextDay();
    Scenario::inspect($this->monitor);

    expect(($this->priceFinding)()->state)->toBe(WebsiteFinding::STATE_RETIRED)
        ->and(WebsiteFinding::query()->reportable()->count())->toBe(0)
        ->and(WebsiteFindingObservation::query()->where('transition', 'retired')->count())->toBe(1);
});

it('keeps findings separate per source and leaves sources without a monitor untouched', function () {
    ($this->setPrice)(355000);
    $other = Scenario::source('second-homes', 'Second Homes');
    Scenario::snapshot($other, [Scenario::plot('101', 'Meadow View', 'available', 410000)]);
    $otherMonitor = Scenario::monitor($other, $this->monitor->config);
    $plain = Scenario::source('unenrolled', 'Unenrolled Homes');

    Scenario::inspect($this->monitor);
    Scenario::inspect($otherMonitor);

    expect(WebsiteFinding::query()->where('monitored_source_id', $this->source->id)->count())->toBe(1)
        ->and(WebsiteFinding::query()->where('monitored_source_id', $other->id)->count())->toBe(1)
        ->and(WebsiteFinding::query()->where('monitored_source_id', $plain->id)->count())->toBe(0)
        ->and(WebsiteInspectionRun::query()->where('monitored_source_id', $plain->id)->count())->toBe(0);
});

it('fails the run without touching findings when the configuration is invalid', function () {
    ($this->setPrice)(355000);
    Scenario::inspect($this->monitor);
    $this->monitor->update(['config' => ['version' => 2]]);

    $run = Scenario::inspect($this->monitor);

    expect($run->status)->toBe(WebsiteInspectionRun::STATUS_FAILED)
        ->and($run->error_message)->toContain('configuration is invalid')
        ->and(($this->priceFinding)()->state)->toBe(WebsiteFinding::STATE_ACTIVE);
});

it('marks runs abandoned by a stopped process as failed', function () {
    $stale = WebsiteInspectionRun::create([
        'monitored_source_id' => $this->source->id,
        'trigger' => 'scheduled',
        'mode' => 'report',
        'status' => WebsiteInspectionRun::STATUS_RUNNING,
        'started_at' => now()->subHours(3),
    ]);

    app(\App\Core\Services\WebsiteIntegrity\WebsiteInspectionService::class)->abandonStaleRuns();

    expect($stale->fresh()->status)->toBe(WebsiteInspectionRun::STATUS_FAILED);
});
