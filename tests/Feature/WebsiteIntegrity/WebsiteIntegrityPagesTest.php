<?php

use App\Core\Models\WebsiteFinding;
use App\Core\Models\WebsiteInspectionRun;
use App\Core\Models\WebsitePageCapture;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Sleep;
use Tests\Support\WebsiteIntegrity\Scenario;

uses(RefreshDatabase::class);

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-12-15 06:10:00', 'UTC'));
    Sleep::fake();
    config()->set('website_integrity.enabled', true);

    $source = Scenario::source();
    Scenario::snapshot($source, [Scenario::plot('101', 'Meadow View', 'available', 410000)]);
    $monitor = Scenario::monitor($source, Scenario::config([Scenario::development('meadow-view', 'Meadow View')]));
    Scenario::renderer()->set('meadow-view', Scenario::page('meadow-view', [], [
        Scenario::entity('meadow-view', 'Meadow View', 355000, 'ZZ1 1AA'),
        '{"broken": ',
    ], Scenario::visible('From £410,000', '1 Example Lane, ZZ1 1AA')));
    $this->run = Scenario::inspect($monitor);
    $this->finding = WebsiteFinding::query()->where('rule', 'starting_price_structured_data')->first();
    $this->user = User::factory()->create();
});

afterEach(function () {
    Carbon::setTestNow();
});

it('requires sign-in for every website integrity page', function () {
    foreach ([
        route('website-integrity.index'),
        route('website-integrity.findings.show', $this->finding),
        route('website-integrity.runs.show', $this->run),
        route('website-integrity.captures.show', WebsitePageCapture::first()),
    ] as $url) {
        $this->get($url)->assertRedirect(route('login'));
    }

    $this->patch(route('website-integrity.findings.update', $this->finding), ['review_status' => 'suppressed'])->assertRedirect(route('login'));
    expect($this->finding->fresh()->review_status)->toBe('open');
});

it('shows monitored sites, findings and the navigation link', function () {
    $this->actingAs($this->user)
        ->get(route('website-integrity.index'))
        ->assertOk()
        ->assertSee('data-test="nav-website-integrity"', false)
        ->assertSee('Example Homes')
        ->assertSee('Starting price in structured data')
        ->assertSee('GBP 355,000');
});

it('hides the navigation link while the feature is switched off', function () {
    config()->set('website_integrity.enabled', false);

    $this->actingAs($this->user)->get(route('dashboard.index'))
        ->assertOk()
        ->assertDontSee('data-test="nav-website-integrity"', false)
        ->assertDontSee('data-test="dashboard-website-integrity"', false);
});

it('shows the website integrity card on the dashboard when switched on', function () {
    $this->actingAs($this->user)->get(route('dashboard.index'))
        ->assertOk()
        ->assertSee('data-test="dashboard-website-integrity"', false);
});

it('shows a finding with value origins, evidence and history', function () {
    $this->actingAs($this->user)
        ->get(route('website-integrity.findings.show', $this->finding))
        ->assertOk()
        ->assertSee('Structured data (added by a script)')
        ->assertSee('Visible on the rendered page')
        ->assertSee('Also present in the server HTML.')
        ->assertSee('Confirmed');
});

it('records a review decision with a note and the reviewer', function () {
    $this->actingAs($this->user)
        ->patch(route('website-integrity.findings.update', $this->finding), ['review_status' => 'acknowledged', 'review_note' => 'Agency asked to fix.'])
        ->assertRedirect(route('website-integrity.findings.show', $this->finding));

    $finding = $this->finding->fresh();
    expect($finding->review_status)->toBe('acknowledged')
        ->and($finding->review_note)->toBe('Agency asked to fix.')
        ->and($finding->reviewed_by_user_id)->toBe($this->user->id);

    $this->actingAs($this->user)
        ->patch(route('website-integrity.findings.update', $this->finding), ['review_status' => 'deleted'])
        ->assertSessionHasErrors('review_status');
});

it('shows an inspection with pages and coverage, and a capture with its structured data blocks', function () {
    $this->actingAs($this->user)
        ->get(route('website-integrity.runs.show', $this->run))
        ->assertOk()
        ->assertSee('Website inspection #'.$this->run->id)
        ->assertSee('Meadow View')
        ->assertSee('Attempt 2');

    $capture = WebsitePageCapture::query()->where('attempt', 1)->first();
    $this->actingAs($this->user)
        ->get(route('website-integrity.captures.show', $capture))
        ->assertOk()
        ->assertSee('Added by script')
        ->assertSee('&quot;lowPrice&quot;: 355000', false)
        ->assertSee('Invalid JSON', false);
});

it('marks completed inspections in the run list', function () {
    expect($this->run->status)->toBe(WebsiteInspectionRun::STATUS_COMPLETED);
});
