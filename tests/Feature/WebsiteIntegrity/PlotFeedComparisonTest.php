<?php

use App\Core\Models\DatasetComparisonRun;
use App\Core\Models\WebsiteFinding;
use App\Core\Models\WebsiteInspectionRun;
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
    $this->monitor = Scenario::monitor($this->source, Scenario::config([
        Scenario::development('meadow-view', 'Meadow View'),
    ]));
    $this->renderer = Scenario::renderer();
    $this->renderer->set('meadow-view', Scenario::page('meadow-view',
        [Scenario::entity('meadow-view', 'Meadow View', 410000, 'ZZ1 1AA')],
        null,
        Scenario::visible('From £410,000', '1 Example Lane, ZZ1 1AA'),
    ));
});

afterEach(function () {
    Carbon::setTestNow();
});

function wiVisibleFinding(): ?WebsiteFinding
{
    return WebsiteFinding::query()->where('rule', Checks::RULE_PRICE_VISIBLE)->first();
}

it('calculates the starting price from available plots only and confirms a mismatch across two plot snapshots', function () {
    Scenario::snapshot($this->source, [
        Scenario::plot('101', 'Meadow View', 'available', 400000),
        Scenario::plot('102', 'Meadow View', 'reserved', 350000),
        Scenario::plot('103', 'Meadow View', 'sold', 340000),
        Scenario::plot('104', 'Meadow View', 'coming_soon', 330000),
        Scenario::plot('201', 'Other Place', 'available', 100000),
    ]);

    Scenario::inspect($this->monitor);

    $finding = wiVisibleFinding();
    expect($finding->state)->toBe(WebsiteFinding::STATE_UNVERIFIED)
        ->and($finding->expected_value)->toBe('GBP 400,000')
        ->and($finding->expected_origin)->toBe(Checks::ORIGIN_PLOT_DATA)
        ->and($finding->observed_value)->toBe('GBP 410,000');

    Carbon::setTestNow(now()->addDay());
    Scenario::snapshot($this->source, [Scenario::plot('101', 'Meadow View', 'available', 400000, 4)]);
    Scenario::inspect($this->monitor);

    expect(wiVisibleFinding()->fresh()->state)->toBe(WebsiteFinding::STATE_ACTIVE)
        ->and(wiVisibleFinding()->severity)->toBe(WebsiteFinding::SEVERITY_ERROR);
});

it('allows a publishing delay after a recent plot change', function () {
    Scenario::snapshot($this->source, [Scenario::plot('101', 'Meadow View', 'available', 400000, 0)]);

    $run = Scenario::inspect($this->monitor);

    expect(wiVisibleFinding())->toBeNull()
        ->and($run->summary['coverage']['publishing_delay'])->toBe(1);
});

it('does not compare with plot data that is stale, failed, cut short or ambiguous', function (callable $prepare, string $reason) {
    $prepare($this->source);

    $run = Scenario::inspect($this->monitor);

    expect(wiVisibleFinding())->toBeNull()
        ->and($run->summary['inconclusive_reasons'][$reason] ?? 0)->toBeGreaterThan(0)
        ->and($run->summary['coverage']['plot_comparison_unavailable'])->toBe(1);
})->with([
    'stale snapshot' => [fn ($s) => Scenario::snapshot($s, [Scenario::plot('101', 'Meadow View', 'available', 400000)], 300), 'feed_stale'],
    'latest ingest failed' => [function ($s) {
        $snapshot = Scenario::snapshot($s, [Scenario::plot('101', 'Meadow View', 'available', 400000)]);
        DatasetComparisonRun::create(['source_id' => $s->id, 'previous_snapshot_id' => $snapshot->id, 'status' => 'failed', 'started_at' => now(), 'finished_at' => now()]);
    }, 'feed_ingest_failed'],
    'pagination limit reached' => [function ($s) {
        $s->update(['http_per_page' => 2, 'http_max_pages' => 1]);
        Scenario::snapshot($s, [Scenario::plot('101', 'Meadow View', 'available', 400000), Scenario::plot('102', 'Meadow View', 'available', 420000)]);
    }, 'feed_truncated'],
    'available plot without a price' => [fn ($s) => Scenario::snapshot($s, [
        Scenario::plot('101', 'Meadow View', 'available', 400000),
        Scenario::plot('102', 'Meadow View', 'available', null),
    ]), 'feed_prices_missing'],
    'conflicting duplicate plot ids' => [fn ($s) => Scenario::snapshot($s, [
        Scenario::plot('101', 'Meadow View', 'available', 400000),
        Scenario::plot('101', 'Meadow View', 'reserved', 400000),
    ]), 'feed_duplicate_ids'],
    'unrecognised status' => [fn ($s) => Scenario::snapshot($s, [Scenario::plot('101', 'Meadow View', 'under offer', 400000)]), 'feed_status_unrecognised'],
    'no plots for the development' => [fn ($s) => Scenario::snapshot($s, [Scenario::plot('201', 'Other Place', 'available', 100000)]), 'feed_mapping_empty'],
]);

it('expects no visible price when plot data has no available plot', function () {
    Scenario::snapshot($this->source, [Scenario::plot('101', 'Meadow View', 'reserved', 400000)]);

    Scenario::inspect($this->monitor);

    expect(wiVisibleFinding()->kind)->toBe('unexpected')
        ->and(wiVisibleFinding()->severity)->toBe(WebsiteFinding::SEVERITY_WARNING);
});

it('skips the comparison for developments without available plots when configured to', function () {
    $config = $this->monitor->config;
    $config['starting_price']['when_no_eligible_plots'] = 'skip';
    $this->monitor->update(['config' => $config]);
    Scenario::snapshot($this->source, [Scenario::plot('101', 'Meadow View', 'reserved', 400000)]);

    Scenario::inspect($this->monitor);

    expect(wiVisibleFinding())->toBeNull();
});

it('handles a feed with its own status vocabulary and prices inherited from house types', function () {
    // Second client shape: raw status values, null plot prices where the price lives on the house type.
    $config = $this->monitor->config;
    $config['starting_price']['eligible_statuses'] = ['for sale'];
    $config['starting_price']['excluded_statuses'] = ['sold stc', 'reserved', 'sold'];
    $this->monitor->update(['config' => $config]);
    Scenario::snapshot($this->source, [
        Scenario::plot('101', 'Meadow View', 'for sale', null),
        Scenario::plot('102', 'Meadow View', 'sold stc', null),
    ]);

    $run = Scenario::inspect($this->monitor);

    expect(wiVisibleFinding())->toBeNull()
        ->and($run->summary['inconclusive_reasons']['feed_prices_missing'])->toBeGreaterThan(0);

    // With plot-data comparison turned off, only the page and its structured data are compared.
    $config['starting_price']['calculation'] = 'none';
    $this->monitor->update(['config' => $config]);
    $run = Scenario::inspect($this->monitor);

    expect($run->feed_status)->toBe(WebsiteInspectionRun::FEED_NOT_USED)
        ->and($run->summary['coverage'] ?? [])->toBe([])
        ->and(WebsiteFinding::count())->toBe(0);
});

it('maps plots by URL prefix when the development label differs', function () {
    $config = $this->monitor->config;
    $config['developments'][0]['feed_labels'] = [];
    $config['developments'][0]['feed_url_prefixes'] = ['/plots/1'];
    $this->monitor->update(['config' => $config]);
    Scenario::snapshot($this->source, [Scenario::plot('101', 'Meadow View Phase 2', 'available', 410000)]);

    $run = Scenario::inspect($this->monitor);

    expect($run->checks_failed)->toBe(0)
        ->and($run->summary['inconclusive_reasons'] ?? [])->not->toHaveKey('feed_mapping_empty');
});
