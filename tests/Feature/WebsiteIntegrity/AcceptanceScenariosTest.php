<?php

use App\Core\Models\WebsiteFinding;
use App\Core\Models\WebsiteInspectionRun;
use App\Domains\Housebuilder\WebsiteIntegrity\HousebuilderDevelopmentCheckSuite as Checks;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Sleep;
use Tests\Support\WebsiteIntegrity\Scenario;

uses(RefreshDatabase::class);

/*
 * Synthetic equivalents of the acceptance examples: four structured data starting price mismatches
 * (two where structured data is lower than the page, two where it is higher), two postcode
 * differences for review, a legitimate sales office address and a coming-soon development.
 * Values are invented; no reference-site data is used.
 */

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-12-15 06:10:00', 'UTC'));
    Sleep::fake();
    config()->set('website_integrity.enabled', true);

    $this->source = Scenario::source();
    Scenario::snapshot($this->source, [
        Scenario::plot('101', 'Meadow View', 'available', 410000),
        Scenario::plot('102', 'Meadow View', 'reserved', 380000),
        Scenario::plot('103', 'Meadow View', 'sold', 360000),
        Scenario::plot('201', 'Orchard Rise', 'available', 395000),
        Scenario::plot('202', 'Orchard Rise', 'available', 420000),
        Scenario::plot('301', 'Riverside Quarter', 'available', 690000),
        Scenario::plot('302', 'Riverside Quarter', 'coming_soon', 640000),
        Scenario::plot('401', 'Chapel Fields', 'available', 455000),
        Scenario::plot('501', 'Elm Green', 'available', 300000),
        Scenario::plot('601', 'Hillcrest Fields', 'available', 520000),
        Scenario::plot('701', 'Beacon Park', 'coming_soon', null),
    ]);

    $this->monitor = Scenario::monitor($this->source, Scenario::config([
        Scenario::development('meadow-view', 'Meadow View'),
        Scenario::development('orchard-rise', 'Orchard Rise'),
        Scenario::development('riverside-quarter', 'Riverside Quarter'),
        Scenario::development('chapel-fields', 'Chapel Fields'),
        Scenario::development('elm-green', 'Elm Green'),
        Scenario::development('hillcrest-fields', 'Hillcrest Fields', [
            'known_postcodes' => [['role' => 'sales_office', 'postcode' => 'ZZ3 9ZZ']],
        ]),
        Scenario::development('beacon-park', 'Beacon Park', ['lifecycle' => 'coming_soon']),
    ]));

    $this->renderer = Scenario::renderer();
    $r = $this->renderer;

    // Structured data added only by a tag manager script: absent from the server HTML.
    $r->set('meadow-view', Scenario::page('meadow-view', [], [
        Scenario::entity('meadow-view', 'Meadow View', '355000', 'ZZ1 1AA'),
    ], Scenario::visible('Prices from £410,000', '1 Example Lane, Exampleton, ZZ1 1AA')));

    // Server HTML is right; a script changes the price after load.
    $r->set('orchard-rise', Scenario::page('orchard-rise',
        [Scenario::entity('orchard-rise', 'Orchard Rise', 395000, 'ZZ2 2BB')],
        [Scenario::entity('orchard-rise', 'Orchard Rise', 400000, 'ZZ2 2BB')],
        Scenario::visible('From £395,000', 'Orchard Road, Exampleton ZZ2 2BB'),
    ));

    // A @graph with an organisation address and a plot offer that must not be mistaken for the development's.
    $riverside = ['@context' => 'https://schema.org', '@graph' => [
        ['@type' => 'Organization', '@id' => '#org', 'name' => 'Example Homes', 'address' => ['@type' => 'PostalAddress', 'postalCode' => 'ZZ9 9ZZ']],
        Scenario::entity('riverside-quarter', 'Riverside Quarter', '665000.00', 'zz1 1ab', [
            'containsPlace' => [['@type' => 'SingleFamilyResidence', 'name' => 'Plot 12', 'offers' => ['@type' => 'Offer', 'price' => 640000, 'priceCurrency' => 'GBP']]],
        ]),
    ]];
    $r->set('riverside-quarter', Scenario::page('riverside-quarter', [$riverside], null, Scenario::visible('Homes from £690,000', 'River Walk, Exampleton, ZZ1 1AA')));

    $r->set('chapel-fields', Scenario::page('chapel-fields',
        [Scenario::entity('chapel-fields', 'Chapel Fields', 475000, 'ZZ5 5CF')],
        null,
        Scenario::visible('£455,000', 'Chapel Lane, ZZ5 5CF'),
    ));

    $r->set('elm-green', Scenario::page('elm-green',
        [Scenario::entity('elm-green', 'Elm Green', 300000, 'ZZ4 8FF')],
        null,
        Scenario::visible('From £300,000', 'Elm Road, Exampleton, ZZ4 7AZ'),
    ));

    // The structured data address is the sales office, which is configured as a known address role.
    $r->set('hillcrest-fields', Scenario::page('hillcrest-fields',
        [Scenario::entity('hillcrest-fields', 'Hillcrest Fields', 520000, 'ZZ3 9ZZ')],
        null,
        Scenario::visible('From £520,000', 'Hillcrest Lane, Exampleton, ZZ3 1AA'),
    ));

    $r->set('beacon-park', Scenario::page('beacon-park',
        [Scenario::entity('beacon-park', 'Beacon Park', null, 'ZZ6 6BP')],
        null,
        ['starting_price' => 'Coming soon', 'postcode' => 'Beacon Road, ZZ6 6BP'],
    ));
});

afterEach(function () {
    Carbon::setTestNow();
});

it('confirms the four structured data price mismatches in both directions as errors', function () {
    $run = Scenario::inspect($this->monitor);

    expect($run->status)->toBe(WebsiteInspectionRun::STATUS_COMPLETED);

    $expected = [
        'meadow-view' => ['GBP 355,000', 'GBP 410,000', 'structured_data:injected'],
        'riverside-quarter' => ['GBP 665,000', 'GBP 690,000', 'structured_data:server'],
        'orchard-rise' => ['GBP 400,000', 'GBP 395,000', 'structured_data:modified'],
        'chapel-fields' => ['GBP 475,000', 'GBP 455,000', 'structured_data:server'],
    ];

    foreach ($expected as $key => [$observed, $visible, $origin]) {
        $finding = Scenario::finding($this->source, $key, Checks::RULE_PRICE_STRUCTURED);
        expect($finding)->not->toBeNull()
            ->and($finding->state)->toBe(WebsiteFinding::STATE_ACTIVE)
            ->and($finding->severity)->toBe(WebsiteFinding::SEVERITY_ERROR)
            ->and($finding->kind)->toBe('mismatch')
            ->and($finding->observed_value)->toBe($observed)
            ->and($finding->observed_origin)->toBe($origin)
            ->and($finding->expected_value)->toBe($visible)
            ->and($finding->expected_origin)->toBe(Checks::ORIGIN_VISIBLE);
    }

    // The visible prices agree with the lowest available plot prices, so no plot-data finding.
    expect(WebsiteFinding::query()->where('rule', Checks::RULE_PRICE_VISIBLE)->count())->toBe(0);
});

it('detects a discrepancy that exists only in script-rendered structured data', function () {
    Scenario::inspect($this->monitor);

    $finding = Scenario::finding($this->source, 'meadow-view', Checks::RULE_PRICE_STRUCTURED);
    $capture = $finding->lastCapture;

    expect($capture->jsonld_server_count)->toBe(0)
        ->and($capture->jsonld_injected_count)->toBe(1)
        ->and($capture->evidence['original']['jsonld_count'])->toBe(0)
        ->and($finding->observed_origin)->toBe('structured_data:injected');
});

it('reports the two postcode differences for review, not as confirmed errors', function () {
    Scenario::inspect($this->monitor);

    foreach (['riverside-quarter' => ['ZZ1 1AB', 'ZZ1 1AA'], 'elm-green' => ['ZZ4 8FF', 'ZZ4 7AZ']] as $key => [$observed, $expected]) {
        $finding = Scenario::finding($this->source, $key, Checks::RULE_POSTCODE_STRUCTURED);
        expect($finding->state)->toBe(WebsiteFinding::STATE_ACTIVE)
            ->and($finding->severity)->toBe(WebsiteFinding::SEVERITY_WARNING)
            ->and($finding->observed_value)->toBe($observed)
            ->and($finding->expected_value)->toBe($expected)
            ->and($finding->message)->toContain('different roles');
    }
});

it('treats a postcode difference as an error only when address roles are configured as equivalent', function () {
    $config = $this->monitor->config;
    $config['postcode'] = ['roles_equivalent' => true];
    $this->monitor->update(['config' => $config]);

    Scenario::inspect($this->monitor);

    expect(Scenario::finding($this->source, 'elm-green', Checks::RULE_POSTCODE_STRUCTURED)->severity)->toBe(WebsiteFinding::SEVERITY_ERROR);
});

it('accepts a legitimate sales office address and a coming-soon development without findings', function () {
    Scenario::inspect($this->monitor);

    expect(WebsiteFinding::query()->whereIn('entity_key', ['hillcrest-fields', 'beacon-park'])->count())->toBe(0);
});

it('ignores organisation addresses and plot offers when reading the development entity', function () {
    Scenario::inspect($this->monitor);

    $finding = Scenario::finding($this->source, 'riverside-quarter', Checks::RULE_PRICE_STRUCTURED);

    expect($finding->observed_value)->toBe('GBP 665,000')
        ->and($finding->observed_value)->not->toContain('640,000')
        ->and(Scenario::finding($this->source, 'riverside-quarter', Checks::RULE_POSTCODE_STRUCTURED)->observed_value)->toBe('ZZ1 1AB');
});

it('detects website and structured data discrepancies without any plot data', function () {
    \App\Core\Models\DatasetComparisonRun::query()->delete();
    \App\Core\Models\DatasetSnapshot::query()->delete();

    $run = Scenario::inspect($this->monitor);

    expect($run->feed_status)->toBe(WebsiteInspectionRun::FEED_UNAVAILABLE)
        ->and(Scenario::finding($this->source, 'meadow-view', Checks::RULE_PRICE_STRUCTURED)->state)->toBe(WebsiteFinding::STATE_ACTIVE)
        ->and($run->summary['inconclusive_reasons']['feed_unavailable'] ?? 0)->toBeGreaterThan(0)
        ->and(WebsiteFinding::query()->where('rule', Checks::RULE_PRICE_VISIBLE)->count())->toBe(0);
});

it('re-renders only pages whose result would be confirmed, after the configured delay', function () {
    Scenario::inspect($this->monitor);

    expect($this->renderer->calls)->toHaveCount(2)
        ->and($this->renderer->calls[1])->toEqualCanonicalizing(['meadow-view', 'orchard-rise', 'riverside-quarter', 'chapel-fields', 'elm-green']);

    Sleep::assertSlept(fn ($duration) => (int) $duration->totalSeconds === 120, 1);
});
