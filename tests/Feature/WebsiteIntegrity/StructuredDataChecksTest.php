<?php

use App\Core\Models\WebsiteFinding;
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
    Scenario::snapshot($this->source, [
        Scenario::plot('101', 'Meadow View', 'available', 410000),
    ]);
    $this->monitor = Scenario::monitor($this->source, Scenario::config([
        Scenario::development('meadow-view', 'Meadow View', ['expected_postcode' => 'ZZ1 1AA']),
    ]));
    $this->renderer = Scenario::renderer();
    $this->visible = Scenario::visible('From £410,000', '1 Example Lane, ZZ1 1AA');
});

afterEach(function () {
    Carbon::setTestNow();
});

function wiPage(array $blocks, ?array $visible = null, array $options = []): RenderedPage
{
    return Scenario::page('meadow-view', $blocks, null, $visible ?? Scenario::visible('From £410,000', '1 Example Lane, ZZ1 1AA'), ...$options);
}

function wiRule(string $rule): ?WebsiteFinding
{
    return WebsiteFinding::query()->where('rule', $rule)->first();
}

it('passes matching values written in different formats', function () {
    $this->renderer->set('meadow-view', wiPage(
        [Scenario::entity('meadow-view', 'Meadow View', '410000.00', 'zz11aa')],
        Scenario::visible('Homes from £410k', '1 Example Lane, ZZ1 1AA'),
    ));

    $run = Scenario::inspect($this->monitor);

    expect(WebsiteFinding::count())->toBe(0)
        ->and($run->checks_failed)->toBe(0)
        ->and($run->checks_passed)->toBeGreaterThanOrEqual(5);
});

it('matches the development entity by URL or name when it has no configured id', function () {
    $node = Scenario::entity('meadow-view', 'Meadow View', 395000, 'ZZ1 1AA');
    unset($node['@id']);
    $node['name'] = 'meadow  view';
    $this->renderer->set('meadow-view', wiPage([$node]));

    Scenario::inspect($this->monitor);

    expect(wiRule(Checks::RULE_PRICE_STRUCTURED)?->observed_value)->toBe('GBP 395,000');
});

it('reports a missing development entity without claiming a price mismatch', function () {
    $this->renderer->set('meadow-view', wiPage([
        ['@context' => 'https://schema.org', '@type' => 'Organization', 'name' => 'Example Homes', 'address' => ['postalCode' => 'ZZ9 9ZZ']],
    ]));

    $run = Scenario::inspect($this->monitor);

    expect(wiRule(Checks::RULE_STRUCTURED_ENTITY)->kind)->toBe('missing')
        ->and(wiRule(Checks::RULE_STRUCTURED_ENTITY)->severity)->toBe(WebsiteFinding::SEVERITY_WARNING)
        ->and(wiRule(Checks::RULE_PRICE_STRUCTURED))->toBeNull()
        ->and($run->summary['inconclusive_reasons']['entity_missing'])->toBeGreaterThan(0);
});

it('reports unparseable JSON-LD as a syntax warning', function () {
    $this->renderer->set('meadow-view', wiPage([
        Scenario::entity('meadow-view', 'Meadow View', 410000, 'ZZ1 1AA'),
        '{"@context": "https://schema.org", "@type": "Residence",',
    ]));

    Scenario::inspect($this->monitor);

    expect(wiRule(Checks::RULE_STRUCTURED_SYNTAX)->kind)->toBe('invalid')
        ->and(wiRule(Checks::RULE_PRICE_STRUCTURED))->toBeNull();
});

it('accepts duplicated identical entities but flags conflicting starting prices', function () {
    $entity = Scenario::entity('meadow-view', 'Meadow View', 410000, 'ZZ1 1AA');
    $this->renderer->set('meadow-view', wiPage([$entity, $entity]));
    Scenario::inspect($this->monitor);
    expect(WebsiteFinding::count())->toBe(0);

    $this->renderer->set('meadow-view', wiPage([$entity, Scenario::entity('meadow-view', 'Meadow View', 395000, 'ZZ1 1AA')]));
    Scenario::inspect($this->monitor);

    $finding = wiRule(Checks::RULE_PRICE_STRUCTURED);
    expect($finding->kind)->toBe('conflicting')
        ->and($finding->severity)->toBe(WebsiteFinding::SEVERITY_WARNING)
        ->and($finding->observed_value)->toBe('GBP 410,000 / GBP 395,000');
});

it('reads the lowest of several direct offers and ignores unrelated offers elsewhere on the page', function () {
    $this->renderer->set('meadow-view', wiPage([
        Scenario::entity('meadow-view', 'Meadow View', null, 'ZZ1 1AA', ['offers' => [
            ['@type' => 'Offer', 'price' => 450000, 'priceCurrency' => 'GBP'],
            ['@type' => 'Offer', 'price' => '410000', 'priceCurrency' => 'GBP'],
        ]]),
        ['@context' => 'https://schema.org', '@type' => 'Product', 'name' => 'Deposit contribution', 'offers' => ['@type' => 'Offer', 'price' => 15000, 'priceCurrency' => 'GBP']],
    ]));

    Scenario::inspect($this->monitor);

    expect(WebsiteFinding::count())->toBe(0);
});

it('flags a structured data price in the wrong currency', function () {
    $node = Scenario::entity('meadow-view', 'Meadow View', 410000, 'ZZ1 1AA');
    $node['offers']['priceCurrency'] = 'EUR';
    $this->renderer->set('meadow-view', wiPage([$node]));

    Scenario::inspect($this->monitor);

    expect(wiRule(Checks::RULE_PRICE_STRUCTURED)->kind)->toBe('currency');
});

it('flags an entity with no offer when the page shows a starting price', function () {
    $this->renderer->set('meadow-view', wiPage([Scenario::entity('meadow-view', 'Meadow View', null, 'ZZ1 1AA')]));

    Scenario::inspect($this->monitor);

    expect(wiRule(Checks::RULE_PRICE_STRUCTURED)->kind)->toBe('missing')
        ->and(wiRule(Checks::RULE_PRICE_STRUCTURED)->severity)->toBe(WebsiteFinding::SEVERITY_WARNING);
});

it('does not read promotional amounts when the price element is ambiguous', function () {
    $this->renderer->set('meadow-view', wiPage(
        [Scenario::entity('meadow-view', 'Meadow View', 395000, 'ZZ1 1AA')],
        ['starting_price' => ['From £410,000', 'Save up to £15,000'], 'postcode' => '1 Example Lane, ZZ1 1AA'],
    ));

    $run = Scenario::inspect($this->monitor);

    // The visible price cannot be read, so structured data is compared with plot data instead,
    // and that comparison waits for a second plot snapshot before it is confirmed.
    $finding = wiRule(Checks::RULE_PRICE_STRUCTURED);
    expect($finding->expected_origin)->toBe(Checks::ORIGIN_PLOT_DATA)
        ->and($finding->expected_value)->toBe('GBP 410,000')
        ->and($finding->state)->toBe(WebsiteFinding::STATE_UNVERIFIED)
        ->and(wiRule(Checks::RULE_PRICE_VISIBLE))->toBeNull()
        ->and($run->summary['inconclusive_reasons']['value_ambiguous'] ?? 0)->toBeGreaterThan(0);
});

it('leaves checks inconclusive when the page never settles or the tag manager did not load', function (array $options, string $reason) {
    $this->renderer->set('meadow-view', wiPage([], null, $options));

    $run = Scenario::inspect($this->monitor);

    expect(WebsiteFinding::count())->toBe(0)
        ->and($run->summary['inconclusive_reasons'][$reason])->toBeGreaterThan(0)
        ->and($run->summary['coverage']['evidence_incomplete'])->toBe(1);
})->with([
    'not settled' => [['settled' => false], 'render_incomplete'],
    'required script missing' => [['gtmLoaded' => false], 'required_script_missing'],
]);

it('expects no structured data price for a development configured as sold out', function () {
    $config = $this->monitor->config;
    $config['developments'][0]['lifecycle'] = 'sold_out';
    $this->monitor->update(['config' => $config]);
    $this->renderer->set('meadow-view', wiPage(
        [Scenario::entity('meadow-view', 'Meadow View', 410000, 'ZZ1 1AA')],
        ['starting_price' => 'Sold out', 'postcode' => '1 Example Lane, ZZ1 1AA'],
    ));

    Scenario::inspect($this->monitor);

    expect(wiRule(Checks::RULE_PRICE_STRUCTURED)->kind)->toBe('unexpected')
        ->and(wiRule(Checks::RULE_PRICE_STRUCTURED)->expected_origin)->toBe(Checks::ORIGIN_LIFECYCLE)
        ->and(wiRule(Checks::RULE_PRICE_VISIBLE))->toBeNull();
});

it('compares the visible postcode with the configured development postcode', function () {
    $this->renderer->set('meadow-view', wiPage(
        [Scenario::entity('meadow-view', 'Meadow View', 410000, 'ZZ1 1AB')],
        Scenario::visible('From £410,000', '1 Example Lane, ZZ1 1AB'),
    ));

    Scenario::inspect($this->monitor);

    expect(wiRule(Checks::RULE_POSTCODE_VISIBLE)->observed_value)->toBe('ZZ1 1AB')
        ->and(wiRule(Checks::RULE_POSTCODE_VISIBLE)->expected_value)->toBe('ZZ1 1AA')
        ->and(wiRule(Checks::RULE_POSTCODE_STRUCTURED))->toBeNull();
});

it('keeps oversized structured data out of the comparison instead of calling it missing', function () {
    $page = wiPage([]);
    $rendered = $page->rendered;
    $rendered['jsonld'] = [['text' => null, 'bytes' => 900000, 'truncated' => true]];
    $rendered['jsonld_total'] = 1;
    $this->renderer->set('meadow-view', new RenderedPage(
        key: $page->key, url: $page->url, ok: true, finalUrl: $page->finalUrl, status: 200, settled: true,
        original: $page->original, rendered: $rendered, requiredScripts: $page->requiredScripts,
    ));

    $run = Scenario::inspect($this->monitor);

    expect(WebsiteFinding::count())->toBe(0)
        ->and($run->summary['inconclusive_reasons']['evidence_truncated'])->toBeGreaterThan(0);
});
