<?php

namespace App\Core\Services\WebsiteIntegrity;

/**
 * Reads commercial values from a schema.org node without guessing: only the node's own `offers`
 * and `address` are read, never prices or addresses of nested places (such as individual plots),
 * related organisations or unrelated nodes elsewhere on the page.
 */
final class SchemaOrgValues
{
    /**
     * The starting price a node states through its own offers:
     *
     * - AggregateOffer: lowPrice (or price, or priceSpecification minPrice/price);
     * - a single Offer: price (or priceSpecification);
     * - several Offers directly on the node: the lowest, marked as derived.
     *
     * @param  array<string, mixed>  $node
     * @return array{pence: int|null, currency: string|null, basis: string, raw: mixed, invalid: bool}|null  Null when the node states no offer.
     */
    public static function startingPrice(array $node, StructuredDataDocument $document): ?array
    {
        if (! array_key_exists('offers', $node)) {
            return null;
        }

        $offers = $document->resolve($node['offers']);
        $list = is_array($offers) && array_is_list($offers) ? $offers : [$offers];

        $candidates = [];
        foreach ($list as $offer) {
            $offer = $document->resolve($offer);
            if (! is_array($offer)) {
                continue;
            }

            $types = StructuredDataDocument::typesOf($offer);
            $isAggregate = in_array('aggregateoffer', $types, true);
            $spec = $document->resolve($offer['priceSpecification'] ?? null);
            $spec = is_array($spec) && array_is_list($spec) ? ($spec[0] ?? null) : $spec;
            $spec = is_array($spec) ? $spec : [];

            $raw = $isAggregate
                ? ($offer['lowPrice'] ?? $offer['price'] ?? $spec['minPrice'] ?? $spec['price'] ?? null)
                : ($offer['price'] ?? $spec['price'] ?? $spec['minPrice'] ?? $offer['lowPrice'] ?? null);

            $currency = $offer['priceCurrency'] ?? $spec['priceCurrency'] ?? null;
            $money = ValueParser::money($raw);

            $candidates[] = [
                'pence' => $money['pence'] ?? null,
                'currency' => is_string($currency) && trim($currency) !== '' ? strtoupper(trim($currency)) : ($money['currency'] ?? null),
                'basis' => $isAggregate ? 'aggregate_low_price' : 'offer_price',
                'raw' => $raw,
                'invalid' => $raw !== null && $money === null,
            ];
        }

        $candidates = array_values(array_filter($candidates, fn (array $c) => $c['raw'] !== null));
        if ($candidates === []) {
            return ['pence' => null, 'currency' => null, 'basis' => 'no_price', 'raw' => null, 'invalid' => false];
        }

        if (count($candidates) === 1) {
            return $candidates[0];
        }

        $aggregates = array_values(array_filter($candidates, fn (array $c) => $c['basis'] === 'aggregate_low_price'));
        if (count($aggregates) === 1) {
            return $aggregates[0];
        }

        $valid = array_values(array_filter($candidates, fn (array $c) => $c['pence'] !== null));
        if ($valid === []) {
            return $candidates[0];
        }

        usort($valid, fn (array $a, array $b) => $a['pence'] <=> $b['pence']);

        return [...$valid[0], 'basis' => 'lowest_of_offers'];
    }

    /**
     * Postcodes stated in the node's own address (PostalAddress, list or plain string).
     *
     * @param  array<string, mixed>  $node
     * @return list<string>
     */
    public static function postcodes(array $node, StructuredDataDocument $document): array
    {
        if (! array_key_exists('address', $node)) {
            return [];
        }

        $address = $document->resolve($node['address']);
        $list = is_array($address) && array_is_list($address) ? $address : [$address];

        $found = [];
        foreach ($list as $entry) {
            $entry = $document->resolve($entry);
            $values = [];
            if (is_string($entry)) {
                $values = ValueParser::postcodesInText($entry);
            } elseif (is_array($entry)) {
                $postcode = ValueParser::postcode($entry['postalCode'] ?? null);
                $values = $postcode !== null ? [$postcode] : [];
            }

            foreach ($values as $value) {
                if (! in_array($value, $found, true)) {
                    $found[] = $value;
                }
            }
        }

        return $found;
    }

    /**
     * @param  array<string, mixed>  $node
     */
    public static function name(array $node): ?string
    {
        $name = $node['name'] ?? null;
        if (is_array($name)) {
            $name = $name['@value'] ?? ($name[0] ?? null);
        }

        return is_string($name) && trim($name) !== '' ? trim(html_entity_decode($name, ENT_QUOTES | ENT_HTML5, 'UTF-8')) : null;
    }

    /**
     * @param  array<string, mixed>  $node
     */
    public static function url(array $node): ?string
    {
        $url = $node['url'] ?? null;
        if (is_array($url)) {
            $url = $url[0] ?? null;
        }

        return is_string($url) && trim($url) !== '' ? trim($url) : null;
    }
}
