<?php

use App\Core\Models\WebsiteFinding;
use App\Core\Models\WebsiteInspectionRun;
use App\Core\Services\WebsiteIntegrity\RenderedPage;
use App\Domains\Housebuilder\WebsiteIntegrity\DevelopmentMonitorConfig;
use App\Domains\Housebuilder\WebsiteIntegrity\HousebuilderDevelopmentCheckSuite as Checks;
use App\Domains\Housebuilder\WebsiteIntegrity\PlotFeedEvidence;
use App\Support\DailyMonitoringSummaryBuilder;
use App\Support\DailyMonitoringSummarySourceSection as Section;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Sleep;
use Tests\Support\WebsiteIntegrity\Scenario;

/*
 * Evidence that is incomplete in any way must not move a finding towards recovery or escalation.
 */

uses(RefreshDatabase::class);

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-12-15 06:10:00', 'UTC'));
    Sleep::fake();
    config()->set('website_integrity.enabled', true);
    config()->set('app.url', 'https://console.example.test');

    $this->source = Scenario::source();
    Scenario::snapshot($this->source, [Scenario::plot('101', 'Meadow View', 'available', 410000)]);
    $this->monitor = Scenario::monitor($this->source, Scenario::config([Scenario::development('meadow-view', 'Meadow View')]));
    $this->renderer = Scenario::renderer();
    $this->page = fn (int $structured, string $visible = 'From £410,000', bool $gtm = true, bool $settled = true) => Scenario::page(
        'meadow-view',
        [Scenario::entity('meadow-view', 'Meadow View', $structured, 'ZZ1 1AA')],
        null,
        Scenario::visible($visible, '1 Example Lane, ZZ1 1AA'),
        $settled,
        $gtm,
    );
    $this->finding = fn (string $rule = Checks::RULE_PRICE_STRUCTURED) => Scenario::finding($this->source, 'meadow-view', $rule);
});

afterEach(function () {
    Carbon::setTestNow();
});

function wiEsNextDay(): void
{
    Carbon::setTestNow(now()->addDay());
}

it('does not recover a finding from a browser batch that ended in an error', function () {
    $this->renderer->set('meadow-view', ($this->page)(355000));
    Scenario::inspect($this->monitor);
    expect(($this->finding)()->state)->toBe(WebsiteFinding::STATE_ACTIVE);

    wiEsNextDay();
    $this->renderer->set('meadow-view', ($this->page)(410000));
    $this->renderer->batchError = 'batch_timeout: the browser batch exceeded 900 seconds';
    $run = Scenario::inspect($this->monitor);

    expect(($this->finding)()->state)->toBe(WebsiteFinding::STATE_ACTIVE)
        ->and($run->status)->toBe(WebsiteInspectionRun::STATUS_PARTIAL)
        ->and($run->error_message)->toContain('batch_timeout')
        ->and($run->summary['inconclusive_reasons'])->toHaveKey('batch_incomplete')
        ->and($run->summary['coverage']['inspection_incomplete'])->toBe(1);

    $section = collect(app(DailyMonitoringSummaryBuilder::class)->buildReport(24)->sources)->firstWhere('sourceKey', 'example-homes:website');
    expect($section->status)->toBe(Section::STATUS_ERRORS)
        ->and(collect($section->issueGroups)->pluck('issueType'))->toContain('website_coverage_inspection_incomplete');
});

it('does not resolve a finding when only the recheck batch ended in an error', function () {
    $this->renderer->set('meadow-view', ($this->page)(355000));
    Scenario::inspect($this->monitor);

    wiEsNextDay();
    $this->renderer->resetAttempts();
    $renderer = $this->renderer;
    $this->renderer->set('meadow-view', function (int $attempt) use ($renderer) {
        if ($attempt === 2) {
            $renderer->batchError = 'browser_exited: the browser process ended unexpectedly';
        }

        return ($this->page)(410000);
    });
    $run = Scenario::inspect($this->monitor);

    expect(($this->finding)()->state)->toBe(WebsiteFinding::STATE_RECOVERING)
        ->and($run->status)->toBe(WebsiteInspectionRun::STATUS_PARTIAL)
        ->and($run->error_message)->toContain('Recheck: browser_exited')
        ->and($run->summary['pages'][0]['verification_incomplete'])->toBeTrue();
});

it('never reports an all-clear for an inspection that stopped early without page coverage', function () {
    WebsiteInspectionRun::create([
        'monitored_source_id' => $this->source->id,
        'trigger' => 'scheduled',
        'mode' => 'report',
        'status' => WebsiteInspectionRun::STATUS_PARTIAL,
        'started_at' => now()->subMinutes(20),
        'finished_at' => now()->subMinutes(18),
        'pages_planned' => 1,
        'pages_inspected' => 1,
        'pages_failed' => 0,
        'error_message' => 'batch_timeout: stopped at https://homes.example.test/developments/meadow-view/',
        'summary' => ['pages' => [], 'coverage' => [], 'coverage_entities' => [], 'feed' => ['status' => 'fresh']],
    ]);

    $section = collect(app(DailyMonitoringSummaryBuilder::class)->buildReport(24)->sources)->firstWhere('sourceKey', 'example-homes:website');

    expect($section->status)->toBe(Section::STATUS_WARNINGS)
        ->and($section->issueGroups[0]->message)->toBe('The inspection did not complete: batch_timeout: stopped at homes.example.test');
});

it('does not conclude visible values when a required script did not load', function () {
    $this->renderer->set('meadow-view', ($this->page)(410000, 'From £395,000', gtm: false));
    $run = Scenario::inspect($this->monitor);

    $reasons = $run->summary['inconclusive_reasons'];
    expect($run->checks_passed)->toBe(0)
        ->and($run->checks_failed)->toBe(0)
        ->and($reasons['required_script_missing'])->toBeGreaterThanOrEqual(4)
        ->and(WebsiteFinding::count())->toBe(0);
});

it('does not report invalid structured data from a page that never settled', function () {
    $this->renderer->set('meadow-view', Scenario::page('meadow-view', ['{"@type": "Residence", "name": '], null, Scenario::visible('From £410,000', 'ZZ1 1AA'), settled: false));
    Scenario::inspect($this->monitor);

    expect(($this->finding)(Checks::RULE_STRUCTURED_SYNTAX))->toBeNull();
});

it('does not compare a visible value when matches or text were clipped', function (array $extract) {
    $page = ($this->page)(355000);
    $rendered = $page->rendered;
    $rendered['extracts']['starting_price'] = ['selector' => '.development-price'] + $extract;
    $this->renderer->set('meadow-view', new RenderedPage(
        key: $page->key, url: $page->url, ok: true, finalUrl: $page->finalUrl, status: 200, settled: true,
        original: $page->original, rendered: $rendered, requiredScripts: $page->requiredScripts, timings: $page->timings,
    ));
    $run = Scenario::inspect($this->monitor);

    expect($run->summary['inconclusive_reasons'])->toHaveKey('value_truncated')
        ->and(($this->finding)(Checks::RULE_PRICE_VISIBLE))->toBeNull();
})->with([
    'more matches than kept' => [['total' => 6, 'matches' => array_fill(0, 5, ['text' => 'From £410,000', 'visible' => true])]],
    'clipped text' => [['total' => 1, 'matches' => [['text' => 'From £410,000', 'clipped' => true, 'visible' => true]]]],
]);

it('keeps identifying query parameters when matching entities by URL', function () {
    $config = Scenario::config([Scenario::development('meadow-view', 'Meadow View', [
        'url' => 'https://'.Scenario::HOST.'/development/?id=1',
        'structured_data' => ['ids' => [], 'names' => ['Not Used'], 'urls' => ['https://'.Scenario::HOST.'/development/?id=1&utm_source=x']],
    ])]);
    $this->monitor->update(['config' => $config]);
    $other = Scenario::entity('other', 'Other Development', 355000, 'ZZ9 9ZZ', ['@id' => 'https://'.Scenario::HOST.'/development/?id=2#dev', 'url' => 'https://'.Scenario::HOST.'/development/?id=2']);
    $own = Scenario::entity('own', 'Own Development', 410000, 'ZZ1 1AA', ['@id' => 'https://'.Scenario::HOST.'/development/?id=1#dev', 'url' => 'https://'.Scenario::HOST.'/development/?utm_medium=y&id=1']);
    $page = Scenario::page('meadow-view', [$other, $own], null, Scenario::visible('From £410,000', 'ZZ1 1AA'), finalUrl: 'https://'.Scenario::HOST.'/development/?id=1');
    $this->renderer->set('meadow-view', $page);

    $run = Scenario::inspect($this->monitor);

    expect($run->checks_failed)->toBe(0)
        ->and(($this->finding)(Checks::RULE_STRUCTURED_ENTITY))->toBeNull();
});

it('maps plots by absolute or path URL prefixes', function (string $prefix, string $outcome) {
    $source = Scenario::source('url-homes');
    Scenario::snapshot($source, [
        array_replace(Scenario::plot('1', 'Unlabelled', 'available', 400000), ['url' => 'https://'.Scenario::HOST.'/developments/meadow-view/plot-1/']),
        array_replace(Scenario::plot('2', 'Unlabelled', 'available', 300000), ['url' => 'https://other.example.test/developments/meadow-view/plot-2/']),
    ]);
    $config = new DevelopmentMonitorConfig(Scenario::config([Scenario::development('meadow-view', 'Meadow View', ['feed_labels' => [], 'feed_url_prefixes' => [$prefix]])]));
    $evidence = PlotFeedEvidence::load($source, $config, now());
    $result = $evidence->startingPrice($config->developments['meadow-view'], $config, now());

    expect($result['outcome'])->toBe($outcome);
    if ($outcome === 'price') {
        expect($result['pence'])->toBe(str_contains($prefix, 'https://') ? 40000000 : 30000000);
    }
})->with([
    'absolute URL on the site host' => ['https://'.Scenario::HOST.'/developments/meadow-view/', 'price'],
    'path on any host' => ['/developments/meadow-view/', 'price'],
    'absolute URL on another host' => ['https://elsewhere.example.test/developments/meadow-view/', 'uncertain'],
]);
