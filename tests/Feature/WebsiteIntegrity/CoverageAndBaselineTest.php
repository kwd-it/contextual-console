<?php

use App\Core\Models\WebsiteCheckBaseline;
use App\Core\Models\WebsiteFinding;
use App\Core\Models\WebsiteInspectionRun;
use App\Core\Models\WebsiteMonitor;
use App\Core\Services\WebsiteIntegrity\WebsiteInspectionService;
use App\Domains\Housebuilder\WebsiteIntegrity\HousebuilderDevelopmentCheckSuite as Checks;
use App\Models\User;
use App\Support\DailyMonitoringSummaryBuilder;
use App\Support\DailyMonitoringSummarySourceSection as Section;
use App\Support\WebsiteIntegrityDigestSections;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Sleep;
use Tests\Support\WebsiteIntegrity\Scenario;

/*
 * Baselines are established per check by its first conclusive evaluation, and coverage is judged
 * from full inspections only: a targeted inspection (--page) updates the findings it evaluates but
 * never stands in for a failed, overdue or incomplete full inspection.
 */

uses(RefreshDatabase::class);

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-12-15 06:10:00', 'UTC'));
    Sleep::fake();
    config()->set('app.url', 'https://console.example.test');
    config()->set('website_integrity.enabled', true);

    $this->source = Scenario::source();
    Scenario::snapshot($this->source, [Scenario::plot('101', 'Meadow View', 'available', 410000)]);
    $this->developments = [
        Scenario::development('meadow-view', 'Meadow View'),
        Scenario::development('orchard-rise', 'Orchard Rise'),
    ];
    $this->monitor = Scenario::monitor($this->source, Scenario::config($this->developments, ['starting_price' => ['calculation' => 'none']]));
    $this->monitor->forceFill(['updated_at' => now()->subDays(10)])->save();
    $this->renderer = Scenario::renderer();

    // Structured data starting price against the price shown on the page (GBP 410,000).
    $this->setPrice = function (string $key, int $structured, array $pageOptions = []) {
        $label = ucwords(str_replace('-', ' ', $key));
        $this->renderer->set($key, Scenario::page(
            $key,
            [Scenario::entity($key, $label, $structured, 'ZZ1 1AA')],
            null,
            Scenario::visible('From £410,000', '1 Example Lane, ZZ1 1AA'),
            ...$pageOptions,
        ));
    };
    $this->price = fn (string $key) => Scenario::finding($this->source, $key, Checks::RULE_PRICE_STRUCTURED);
    $this->priceIdentity = fn (string $key) => 'development:'.$key.'|'.Checks::RULE_PRICE_STRUCTURED.'|offers.lowPrice';
    $this->targeted = fn (string ...$pages) => Scenario::inspect($this->monitor, ['trigger' => WebsiteInspectionService::TRIGGER_MANUAL, 'pages' => array_values($pages)]);
    $this->full = fn () => Scenario::inspect($this->monitor, ['trigger' => WebsiteInspectionService::TRIGGER_SCHEDULED]);

    ($this->setPrice)('meadow-view', 410000);
    ($this->setPrice)('orchard-rise', 410000);
});

afterEach(function () {
    Carbon::setTestNow();
});

function wcsNextDay(): void
{
    Carbon::setTestNow(now()->addDay());
}

function wcsSection(): ?Section
{
    Carbon::setTestNow(now()->setTime(6, 30));
    foreach (app(DailyMonitoringSummaryBuilder::class)->buildReport(24)->sources as $section) {
        if (str_ends_with($section->sourceKey, ':website')) {
            return $section;
        }
    }

    return null;
}

/** @return list<string> */
function wcsGroupTypes(Section $section): array
{
    return array_map(fn ($g) => (string) $g->issueType, $section->issueGroups);
}

it('records a page-limited inspection as targeted and a full page list as full', function () {
    $targeted = ($this->targeted)('meadow-view');
    $full = ($this->targeted)('meadow-view', 'orchard-rise');
    $scheduled = ($this->full)();

    expect($targeted->scope)->toBe(WebsiteInspectionRun::SCOPE_TARGETED)
        ->and($targeted->pages_planned)->toBe(1)
        ->and($full->scope)->toBe(WebsiteInspectionRun::SCOPE_FULL)
        ->and($scheduled->scope)->toBe(WebsiteInspectionRun::SCOPE_FULL);
});

it('establishes baselines only for the checks a targeted commissioning inspection evaluated', function () {
    ($this->setPrice)('meadow-view', 355000);
    ($this->setPrice)('orchard-rise', 300000);

    ($this->targeted)('meadow-view');

    expect(($this->price)('meadow-view')->is_baseline)->toBeTrue()
        ->and(($this->price)('orchard-rise'))->toBeNull()
        ->and(WebsiteCheckBaseline::where('entity_key', 'orchard-rise')->exists())->toBeFalse();

    // The first full inspection evaluates Orchard Rise for the first time: its discrepancy was
    // already there, so it is not reported as new.
    wcsNextDay();
    ($this->full)();

    $orchard = ($this->price)('orchard-rise');
    expect($orchard->is_baseline)->toBeTrue()
        ->and($orchard->state)->toBe(WebsiteFinding::STATE_ACTIVE)
        ->and(WebsiteIntegrityDigestSections::transition($orchard, now()->subDay()))->toBeNull()
        ->and(($this->price)('meadow-view')->is_baseline)->toBeTrue();
});

it('reports a discrepancy as new only after its check was evaluated conclusively', function () {
    ($this->full)();
    expect(WebsiteFinding::count())->toBe(0)
        ->and(WebsiteCheckBaseline::where('identity', ($this->priceIdentity)('orchard-rise'))->value('first_outcome'))->toBe('pass');

    wcsNextDay();
    ($this->setPrice)('orchard-rise', 300000);
    ($this->full)();

    $orchard = ($this->price)('orchard-rise');
    expect($orchard->is_baseline)->toBeFalse()
        ->and($orchard->state)->toBe(WebsiteFinding::STATE_ACTIVE)
        ->and(WebsiteIntegrityDigestSections::transition($orchard, now()->subHour()))->toBe('new');
});

it('gives a development added to the configuration later its own baseline', function () {
    ($this->full)();

    $config = Scenario::config([...$this->developments, Scenario::development('beacon-park', 'Beacon Park')], ['starting_price' => ['calculation' => 'none']]);
    $this->monitor->update(['config' => $config, 'config_hash' => hash('sha256', (string) json_encode($config))]);
    ($this->setPrice)('beacon-park', 330000);

    wcsNextDay();
    ($this->full)();

    $beacon = ($this->price)('beacon-park');
    expect($beacon->is_baseline)->toBeTrue()
        ->and($beacon->state)->toBe(WebsiteFinding::STATE_ACTIVE)
        ->and(WebsiteIntegrityDigestSections::transition($beacon, now()->subHour()))->toBeNull();
});

it('establishes no baseline from inconclusive or incomplete evidence', function () {
    // An unsettled page and a batch that ended in an error: nothing is conclusive.
    ($this->setPrice)('meadow-view', 355000, ['settled' => false]);
    $this->renderer->batchError = 'browser_exited: the browser stopped';
    ($this->full)();

    expect(WebsiteCheckBaseline::where('identity', ($this->priceIdentity)('meadow-view'))->exists())->toBeFalse()
        ->and(WebsiteCheckBaseline::where('identity', ($this->priceIdentity)('orchard-rise'))->exists())->toBeFalse()
        ->and(WebsiteFinding::count())->toBe(0);

    // The first complete evidence shows the discrepancy: it was present from the start.
    wcsNextDay();
    $this->renderer->batchError = null;
    ($this->setPrice)('meadow-view', 355000);
    ($this->full)();

    expect(($this->price)('meadow-view')->is_baseline)->toBeTrue()
        ->and(WebsiteCheckBaseline::where('identity', ($this->priceIdentity)('meadow-view'))->value('first_outcome'))->toBe('fail');
});

it('treats a discrepancy that returns after a verified pass as new', function () {
    // Seen once at commissioning, gone on the recheck: not confirmed.
    $this->renderer->set('meadow-view', fn (int $attempt) => Scenario::page(
        'meadow-view',
        [Scenario::entity('meadow-view', 'Meadow View', $attempt === 1 ? 355000 : 410000, 'ZZ1 1AA')],
        null,
        Scenario::visible('From £410,000', '1 Example Lane, ZZ1 1AA'),
    ));
    ($this->full)();
    expect(($this->price)('meadow-view')->state)->toBe(WebsiteFinding::STATE_TRANSIENT);

    wcsNextDay();
    ($this->setPrice)('meadow-view', 355000);
    ($this->full)();

    $meadow = ($this->price)('meadow-view');
    expect($meadow->state)->toBe(WebsiteFinding::STATE_ACTIVE)
        ->and($meadow->is_baseline)->toBeFalse()
        ->and(WebsiteIntegrityDigestSections::transition($meadow, now()->subHour()))->toBe('new');
});

it('starts a fresh baseline for a check removed from the configuration and added back', function () {
    ($this->full)();

    $only = Scenario::config([$this->developments[0]], ['starting_price' => ['calculation' => 'none']]);
    $this->monitor->update(['config' => $only, 'config_hash' => hash('sha256', (string) json_encode($only))]);
    wcsNextDay();
    ($this->full)();
    expect(WebsiteCheckBaseline::where('entity_key', 'orchard-rise')->exists())->toBeFalse()
        ->and(WebsiteCheckBaseline::where('entity_key', 'meadow-view')->exists())->toBeTrue();

    $both = Scenario::config($this->developments, ['starting_price' => ['calculation' => 'none']]);
    $this->monitor->update(['config' => $both, 'config_hash' => hash('sha256', (string) json_encode($both))]);
    ($this->setPrice)('orchard-rise', 300000);
    wcsNextDay();
    ($this->full)();

    expect(($this->price)('orchard-rise')->is_baseline)->toBeTrue();
});

it('does not let a successful targeted inspection conceal a failed scheduled inspection', function () {
    ($this->full)();

    wcsNextDay();
    $this->renderer->pages = [];
    $this->renderer->batchError = 'browser_launch_failed: could not start the browser';
    $failed = ($this->full)();
    expect($failed->status)->toBe(WebsiteInspectionRun::STATUS_FAILED);

    $this->renderer->batchError = null;
    ($this->setPrice)('meadow-view', 410000);
    ($this->setPrice)('orchard-rise', 410000);
    Carbon::setTestNow(now()->addMinutes(5));
    $targeted = ($this->targeted)('meadow-view');
    expect($targeted->status)->toBe(WebsiteInspectionRun::STATUS_COMPLETED);

    $section = wcsSection();
    expect($section->status)->toBe(Section::STATUS_FAILING)
        ->and($section->statusDetail)->toContain('Latest full website inspection failed')
        ->and($section->statusDetail)->toContain('A targeted inspection ran since the last full inspection (1 page at')
        ->and($section->statusDetail)->toContain('it does not count as a full inspection')
        ->and($section->runShowUrl)->toBe(route('website-integrity.runs.show', $failed, absolute: true));

    $user = User::factory()->create();
    $this->actingAs($user)->get(route('dashboard.index'))
        ->assertOk()
        ->assertSee('Latest full inspection failed for one site');
    $this->actingAs($user)->get(route('website-integrity.index'))
        ->assertOk()
        ->assertSee('Latest full inspection')
        ->assertSee('Since then:', false)
        ->assertSee('targeted inspection</a> of 1 page, completed (not counted as coverage)', false);
    $this->actingAs($user)->get(route('website-integrity.runs.show', $targeted))
        ->assertOk()
        ->assertSee('Targeted: only the pages listed below.');
});

it('reports an overdue full inspection as missing even after a targeted inspection', function () {
    ($this->full)();

    Carbon::setTestNow(now()->addDays(2));
    ($this->targeted)('meadow-view');

    $section = wcsSection();
    expect($section->status)->toBe(Section::STATUS_MISSING)
        ->and($section->statusDetail)->toContain('No full website inspection in the last 24 hours')
        ->and($section->statusDetail)->toContain('A targeted inspection ran since the last full inspection');
});

it('keeps the coverage gaps of an incomplete full inspection after a targeted inspection', function () {
    unset($this->renderer->pages['orchard-rise']);
    $partial = ($this->full)();
    expect($partial->status)->toBe(WebsiteInspectionRun::STATUS_PARTIAL);

    ($this->setPrice)('orchard-rise', 410000);
    Carbon::setTestNow(now()->addMinutes(5));
    expect(($this->targeted)('orchard-rise')->status)->toBe(WebsiteInspectionRun::STATUS_COMPLETED);

    $section = wcsSection();
    expect($section->status)->toBe(Section::STATUS_WARNINGS)
        ->and(wcsGroupTypes($section))->toContain(WebsiteIntegrityDigestSections::ISSUE_TYPE_COVERAGE_PREFIX.'pages_failed')
        ->and($section->statusDetail)->toContain('Inspected 1 of 2 pages');
});

it('does not report a source as covered when only targeted inspections have run', function () {
    ($this->targeted)('meadow-view');

    $section = wcsSection();
    expect($section->status)->toBe(Section::STATUS_MISSING)
        ->and($section->statusDetail)->toContain('No full website inspection has run yet.')
        ->and($section->statusDetail)->toContain('A targeted inspection ran in this period');

    $this->actingAs(User::factory()->create())->get(route('dashboard.index'))
        ->assertOk()
        ->assertSee('No full inspection yet for one monitored site');
});

it('shows genuine recovery from a full inspection and verified finding recoveries from a targeted one', function () {
    ($this->setPrice)('meadow-view', 355000);
    ($this->full)();
    expect(($this->price)('meadow-view')->state)->toBe(WebsiteFinding::STATE_ACTIVE);

    wcsNextDay();
    $this->renderer->batchError = 'browser_launch_failed: could not start the browser';
    $pages = $this->renderer->pages;
    $this->renderer->pages = [];
    expect(($this->full)()->status)->toBe(WebsiteInspectionRun::STATUS_FAILED)
        ->and(($this->price)('meadow-view')->state)->toBe(WebsiteFinding::STATE_ACTIVE);

    // A targeted inspection verifies that the price was corrected: the finding resolves (two
    // passes, the second from the in-run recheck), but the source is still failing.
    $this->renderer->batchError = null;
    $this->renderer->pages = $pages;
    ($this->setPrice)('meadow-view', 410000);
    Carbon::setTestNow(now()->addMinutes(5));
    ($this->targeted)('meadow-view');
    expect(($this->price)('meadow-view')->state)->toBe(WebsiteFinding::STATE_RESOLVED);

    $afterTargeted = wcsSection();
    expect($afterTargeted->status)->toBe(Section::STATUS_FAILING)
        ->and(wcsGroupTypes($afterTargeted))->toContain(WebsiteIntegrityDigestSections::ISSUE_TYPE_RESOLVED);

    // A later full inspection that succeeds is a genuine recovery.
    Carbon::setTestNow(now()->setTime(6, 20));
    ($this->full)();
    $recovered = wcsSection();
    expect($recovered->status)->toBe(Section::STATUS_RECOVERED)
        ->and($recovered->statusDetail)->toContain('1 inspection failed in this period, then the latest inspection completed');
});

it('follows the documented commissioning sequence without bypassing the global switch', function () {
    $this->monitor->delete();
    WebsiteInspectionRun::query()->delete();
    $file = tempnam(sys_get_temp_dir(), 'wi').'.json';
    file_put_contents($file, json_encode(Scenario::config($this->developments, ['starting_price' => ['calculation' => 'none']])));
    ($this->setPrice)('orchard-rise', 300000);

    try {
        // 1-3: deployed switched off, configuration stored disabled and in observation mode.
        config()->set('website_integrity.enabled', false);
        $this->artisan('contextual-console:website-integrity:configure', ['source' => 'example-homes', '--file' => $file])->assertExitCode(0);
        $monitor = WebsiteMonitor::sole();
        expect($monitor->enabled)->toBeFalse()->and($monitor->mode)->toBe(WebsiteMonitor::MODE_OBSERVE);

        // --force overrides only the monitor's own switch, never the global one.
        $this->artisan('contextual-console:website-integrity:inspect', ['source' => 'example-homes', '--force' => true, '--page' => ['meadow-view']])
            ->expectsOutputToContain('switched off')
            ->assertExitCode(1);
        expect(WebsiteInspectionRun::count())->toBe(0);

        // 4: global switch on. The disabled monitor is not inspected on schedule and stays out of the digest.
        config()->set('website_integrity.enabled', true);
        $this->artisan('contextual-console:website-integrity:inspect', ['--scheduled' => true])
            ->expectsOutputToContain('No enabled website monitors')
            ->assertExitCode(0);
        expect(WebsiteInspectionRun::count())->toBe(0);

        // 5: targeted commissioning inspection of one development.
        $this->artisan('contextual-console:website-integrity:inspect', ['source' => 'example-homes', '--force' => true, '--page' => ['meadow-view']])
            ->expectsOutputToContain('status=completed mode=observe pages=1/1')
            ->assertExitCode(0);
        $commissioning = WebsiteInspectionRun::sole();
        expect($commissioning->scope)->toBe(WebsiteInspectionRun::SCOPE_TARGETED)
            ->and($monitor->fresh()->enabled)->toBeFalse()
            ->and(WebsiteCheckBaseline::where('entity_key', 'orchard-rise')->exists())->toBeFalse()
            ->and(wcsSection())->toBeNull();

        // 6: enabled in observation mode: daily full inspections, still nothing in the digest.
        Carbon::setTestNow(Carbon::parse('2026-12-16 06:10:00', 'UTC'));
        $this->artisan('contextual-console:website-integrity:configure', ['source' => 'example-homes', '--enable' => true])->assertExitCode(0);
        $this->artisan('contextual-console:website-integrity:inspect', ['--scheduled' => true])
            ->expectsOutputToContain('status=completed mode=observe pages=2/2')
            ->assertExitCode(0);
        expect(WebsiteInspectionRun::latest('id')->first()->scope)->toBe(WebsiteInspectionRun::SCOPE_FULL)
            ->and(($this->price)('orchard-rise')->is_baseline)->toBeTrue()
            ->and(wcsSection())->toBeNull();

        // 7: report mode: the section is judged from the full inspection.
        $this->artisan('contextual-console:website-integrity:configure', ['source' => 'example-homes', '--mode' => 'report'])->assertExitCode(0);
        $section = wcsSection();
        expect($section)->not->toBeNull()
            ->and($section->status)->toBe(Section::STATUS_ERRORS)
            ->and($section->statusDetail)->toContain('Inspected 2 of 2 pages')
            ->and($section->issueGroups[0]->examples[0]->transition)->toBeNull();
    } finally {
        @unlink($file);
    }
});
