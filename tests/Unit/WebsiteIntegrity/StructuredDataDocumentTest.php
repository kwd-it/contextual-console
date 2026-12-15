<?php

use App\Core\Services\WebsiteIntegrity\SchemaOrgValues;
use App\Core\Services\WebsiteIntegrity\StructuredDataDocument;

function sddBlock(array|string $data): array
{
    return ['text' => is_string($data) ? $data : json_encode($data)];
}

it('classifies rendered blocks as server, modified or injected', function () {
    $server = ['@context' => 'https://schema.org', '@type' => 'Organization', 'name' => 'Example Homes'];
    $original = ['@context' => 'https://schema.org', '@type' => 'Residence', 'name' => 'Meadow View', 'offers' => ['@type' => 'AggregateOffer', 'lowPrice' => 1]];
    $modified = array_replace($original, ['offers' => ['@type' => 'AggregateOffer', 'lowPrice' => 2]]);
    $injected = ['@context' => 'https://schema.org', '@type' => 'FAQPage'];

    $document = new StructuredDataDocument(
        [sddBlock($server), sddBlock($original)],
        [sddBlock($server), sddBlock($modified), sddBlock($injected)],
    );

    expect(array_column($document->blocks(), 'origin'))->toBe(['server', 'modified', 'injected'])
        ->and($document->removedServerBlockCount())->toBe(0);
});

it('counts server blocks removed by scripts and tolerates HTML comment wrappers', function () {
    $document = new StructuredDataDocument(
        [sddBlock(['@type' => 'Residence']), sddBlock(['@type' => 'Organization'])],
        [sddBlock('<!-- {"@type": "Organization"} -->')],
    );

    expect($document->removedServerBlockCount())->toBe(1)
        ->and($document->blocks()[0]['valid'])->toBeTrue();
});

it('flattens lists, graphs and nested nodes and resolves references', function () {
    $document = new StructuredDataDocument([], [
        sddBlock([
            ['@type' => 'WebPage', 'name' => 'Page'],
            ['@context' => 'https://schema.org', '@graph' => [
                ['@type' => 'AggregateOffer', '@id' => '#offer', 'lowPrice' => '410000', 'priceCurrency' => 'GBP'],
                ['@type' => ['Place', 'Residence'], '@id' => '#meadow-view', 'name' => 'Meadow View', 'offers' => ['@id' => '#offer']],
            ]],
        ]),
        sddBlock('{"@type": "Residence", "name": '),
    ]);

    $types = array_map(fn ($n) => implode('+', $n['types']), $document->nodes());
    $entity = collect($document->nodes())->firstWhere('id', '#meadow-view');

    expect($types)->toContain('webpage', 'aggregateoffer', 'place+residence')
        ->and($document->invalidBlockCount())->toBe(1)
        ->and(SchemaOrgValues::startingPrice($entity['data'], $document)['pence'])->toBe(41000000)
        ->and(SchemaOrgValues::startingPrice($entity['data'], $document)['basis'])->toBe('aggregate_low_price');
});

it('reads only the node\'s own address and offers', function () {
    $document = new StructuredDataDocument([], [sddBlock([
        '@type' => 'Residence',
        'name' => 'Meadow View',
        'address' => [['@type' => 'PostalAddress', 'postalCode' => 'zz1 1aa'], 'Sales office, ZZ3 9ZZ'],
        'containsPlace' => [['@type' => 'House', 'offers' => ['@type' => 'Offer', 'price' => 1]]],
    ])]);
    $node = $document->nodes()[0]['data'];

    expect(SchemaOrgValues::postcodes($node, $document))->toBe(['ZZ1 1AA', 'ZZ3 9ZZ'])
        ->and(SchemaOrgValues::startingPrice($node, $document))->toBeNull();
});
