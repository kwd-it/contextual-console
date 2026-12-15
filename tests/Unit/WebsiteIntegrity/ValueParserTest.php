<?php

use App\Core\Services\WebsiteIntegrity\ValueParser;

it('parses structured data money values', function (mixed $input, ?int $pence) {
    expect(ValueParser::money($input)['pence'] ?? null)->toBe($pence);
})->with([
    'integer' => [410000, 41000000],
    'float' => [410000.5, 41000050],
    'decimal string' => ['410000.00', 41000000],
    'with symbol and commas' => ['£410,000', 41000000],
    'with currency code' => ['GBP 410000', 41000000],
    'not a price' => ['POA', null],
    'empty' => ['', null],
    'null' => [null, null],
    'array' => [[1], null],
]);

it('finds amounts in visible text', function (string $text, array $amounts) {
    expect(array_column(ValueParser::moneyInText($text), 'pence'))->toBe($amounts);
})->with([
    'prices from' => ['Prices from £410,000', [41000000]],
    'thousands suffix' => ['Homes from £410k', [41000000]],
    'millions' => ['From £1.25m', [125000000]],
    'two amounts' => ['From £410,000 - save £15,000', [41000000, 1500000]],
    'no currency' => ['Plot 12, 3 bedrooms', []],
]);

it('formats amounts in plain ASCII', function () {
    expect(ValueParser::formatMoney(41000000))->toBe('GBP 410,000')
        ->and(ValueParser::formatMoney(41000050))->toBe('GBP 410,000.50');
});

it('normalises UK postcodes and finds them in text', function () {
    expect(ValueParser::postcode('zz11aa'))->toBe('ZZ1 1AA')
        ->and(ValueParser::postcode(' ZZ1  1AB '))->toBe('ZZ1 1AB')
        ->and(ValueParser::postcode('NOT A POSTCODE'))->toBeNull()
        ->and(ValueParser::postcodesInText('Sales office ZZ3 9ZZ, site ZZ3 1AA and zz3 9zz'))->toBe(['ZZ3 9ZZ', 'ZZ3 1AA']);
});
