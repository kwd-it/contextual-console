<?php

namespace App\Domains\Housebuilder\WebsiteIntegrity;

use App\Core\Models\WebsiteFinding;
use App\Core\Models\WebsiteMonitor;
use App\Core\Services\WebsiteIntegrity\CheckResult;
use App\Core\Services\WebsiteIntegrity\RenderedPage;
use App\Core\Services\WebsiteIntegrity\RenderJob;
use App\Core\Services\WebsiteIntegrity\SchemaOrgValues;
use App\Core\Services\WebsiteIntegrity\StructuredDataDocument;
use App\Core\Services\WebsiteIntegrity\SuitePreparation;
use App\Core\Services\WebsiteIntegrity\ValueParser;
use App\Core\Services\WebsiteIntegrity\WebsiteCheckSuite;
use Carbon\CarbonInterface;

/**
 * Checks one public page per housebuilder development:
 *
 * - structured_data_syntax: every JSON-LD block on the rendered page parses;
 * - structured_data_entity: the rendered page carries a structured data entity for the development;
 * - starting_price_structured_data: that entity's own offer agrees with the visible starting price
 *   (or, when no visible price can be read, with the price calculated from plot data);
 * - starting_price_visible: the visible starting price agrees with the lowest price of published
 *   plots whose status is eligible (only where the site's rules support that calculation);
 * - postcode_structured_data / postcode_visible: postcodes agree, allowing known address roles such
 *   as a sales office.
 *
 * Every comparison needs complete evidence on both sides; anything less is inconclusive and never
 * resolves an existing finding.
 */
final class HousebuilderDevelopmentCheckSuite implements WebsiteCheckSuite
{
    public const PROFILE = 'housebuilder_developments';

    public const ENTITY_TYPE = 'development';

    public const RULE_STRUCTURED_SYNTAX = 'structured_data_syntax';

    public const RULE_STRUCTURED_ENTITY = 'structured_data_entity';

    public const RULE_PRICE_STRUCTURED = 'starting_price_structured_data';

    public const RULE_PRICE_VISIBLE = 'starting_price_visible';

    public const RULE_POSTCODE_STRUCTURED = 'postcode_structured_data';

    public const RULE_POSTCODE_VISIBLE = 'postcode_visible';

    /** @var list<string> */
    public const RULES = [
        self::RULE_STRUCTURED_SYNTAX,
        self::RULE_STRUCTURED_ENTITY,
        self::RULE_PRICE_STRUCTURED,
        self::RULE_PRICE_VISIBLE,
        self::RULE_POSTCODE_STRUCTURED,
        self::RULE_POSTCODE_VISIBLE,
    ];

    public const ORIGIN_VISIBLE = 'visible';

    public const ORIGIN_PLOT_DATA = 'plot_data';

    public const ORIGIN_CONFIGURATION = 'configuration';

    public const ORIGIN_LIFECYCLE = 'lifecycle';

    public function validate(array $config): array
    {
        return DevelopmentMonitorConfig::validate($config, (int) config('website_integrity.browser.max_pages', 60));
    }

    public function renderJob(WebsiteMonitor $monitor): RenderJob
    {
        $config = new DevelopmentMonitorConfig((array) $monitor->config);

        $pages = [];
        foreach ($config->developments as $development) {
            $pages[] = [
                'key' => $development['key'],
                'url' => $development['url'],
                'selectors' => array_map(fn (array $s) => $s['selector'], $development['selectors']),
            ];
        }

        return new RenderJob(
            pages: $pages,
            allowedHosts: $config->allowedHosts,
            allowedScriptHosts: $config->allowedScriptHosts,
            requiredScriptPrefixes: $config->requiredScripts,
            blockedUrlPatterns: $config->blockedUrlPatterns,
        );
    }

    public function prepare(WebsiteMonitor $monitor, CarbonInterface $now): SuitePreparation
    {
        $config = new DevelopmentMonitorConfig((array) $monitor->config);
        $feed = PlotFeedEvidence::load($monitor->monitoredSource, $config, $now);

        return new SuitePreparation(
            data: ['config' => $config, 'feed' => $feed],
            plotSnapshotId: $feed->snapshotId,
            feedStatus: $feed->status,
            notes: [
                'feed_detail' => $feed->detail,
                'feed_reason' => $feed->reason,
                'feed_captured_at' => $feed->capturedAt?->toIso8601String(),
                'recheck_delay_seconds' => $config->recheckDelaySeconds,
            ],
        );
    }

    public function entityKeys(WebsiteMonitor $monitor): array
    {
        return array_keys((new DevelopmentMonitorConfig((array) $monitor->config))->developments);
    }

    public function exceptions(WebsiteMonitor $monitor): array
    {
        return (new DevelopmentMonitorConfig((array) $monitor->config))->exceptions;
    }

    public function recheckDelaySeconds(WebsiteMonitor $monitor): int
    {
        return (new DevelopmentMonitorConfig((array) $monitor->config))->recheckDelaySeconds;
    }

    public function pageLabel(WebsiteMonitor $monitor, string $pageKey): string
    {
        $config = new DevelopmentMonitorConfig((array) $monitor->config);

        return $config->development($pageKey)['label'] ?? $pageKey;
    }

    public function evaluate(WebsiteMonitor $monitor, RenderedPage $page, SuitePreparation $preparation, CarbonInterface $now): array
    {
        /** @var DevelopmentMonitorConfig $config */
        $config = $preparation->data['config'];
        /** @var PlotFeedEvidence $feed */
        $feed = $preparation->data['feed'];

        $dev = $config->development($page->key);
        if ($dev === null) {
            return [];
        }

        $pageUrl = $page->finalUrl ?? $dev['url'];
        $make = fn (string $rule, ?string $field, string $outcome, array $args = []) => new CheckResult(...[
            'entityType' => self::ENTITY_TYPE,
            'entityKey' => $dev['key'],
            'entityLabel' => $dev['label'],
            'rule' => $rule,
            'field' => $field,
            'outcome' => $outcome,
            'pageKey' => $page->key,
            'pageUrl' => $pageUrl,
        ] + $args);

        $selling = $dev['lifecycle'] === DevelopmentMonitorConfig::LIFECYCLE_SELLING;
        $comparesFeed = $config->calculates() && $selling && isset($dev['selectors']['starting_price']);
        $comparesVisiblePostcode = $dev['expected_postcode'] !== null && isset($dev['selectors']['postcode']);

        if (! $page->ok) {
            $reason = 'page_failed';
            $results = [
                $make(self::RULE_STRUCTURED_SYNTAX, null, CheckResult::OUTCOME_INCONCLUSIVE, ['reason' => $reason]),
                $make(self::RULE_STRUCTURED_ENTITY, null, CheckResult::OUTCOME_INCONCLUSIVE, ['reason' => $reason]),
                $make(self::RULE_PRICE_STRUCTURED, 'offers.lowPrice', CheckResult::OUTCOME_INCONCLUSIVE, ['reason' => $reason]),
                $make(self::RULE_POSTCODE_STRUCTURED, 'address.postalCode', CheckResult::OUTCOME_INCONCLUSIVE, ['reason' => $reason]),
            ];
            if ($comparesFeed) {
                $results[] = $make(self::RULE_PRICE_VISIBLE, 'visible', CheckResult::OUTCOME_INCONCLUSIVE, ['reason' => $reason]);
            }
            if ($comparesVisiblePostcode) {
                $results[] = $make(self::RULE_POSTCODE_VISIBLE, 'visible', CheckResult::OUTCOME_INCONCLUSIVE, ['reason' => $reason]);
            }

            return $results;
        }

        $document = new StructuredDataDocument($page->originalJsonLd(), $page->renderedJsonLd());
        $complete = $page->renderComplete();
        $incomplete = $page->incompleteReason();
        $entities = $this->entities($document, $dev, $config, $page);
        $visiblePrice = $this->visiblePrice($page, $dev);
        $calc = $config->calculates() && $selling ? $feed->startingPrice($dev, $config, $now) : null;
        $feedToken = $feed->snapshotId !== null ? 'plot_snapshot:'.$feed->snapshotId : null;

        $results = [];
        $results[] = $this->syntaxCheck($make, $document, $complete, $incomplete);
        $results[] = $this->entityCheck($make, $document, $entities, $complete, $incomplete, $dev);
        $results[] = $this->structuredPriceCheck($make, $document, $entities, $complete, $incomplete, $dev, $config, $visiblePrice, $calc, $feedToken);
        if ($comparesFeed) {
            $results[] = $this->visiblePriceCheck($make, $page, $visiblePrice, $calc, $config, $feedToken, $feed);
        }

        $visiblePostcode = $this->visiblePostcode($page, $dev);
        $results[] = $this->structuredPostcodeCheck($make, $document, $entities, $complete, $incomplete, $dev, $config, $visiblePostcode);
        if ($comparesVisiblePostcode) {
            $results[] = $this->visiblePostcodeCheck($make, $page, $dev, $visiblePostcode);
        }

        return $results;
    }

    /**
     * Nodes that are the development itself: an accepted type and a configured @id, URL or name.
     * Nothing is matched by position on the page.
     *
     * @param  array<string, mixed>  $dev
     * @return list<array{block: int, origin: string, path: string, depth: int, types: list<string>, id: string|null, data: array<string, mixed>}>
     */
    private function entities(StructuredDataDocument $document, array $dev, DevelopmentMonitorConfig $config, RenderedPage $page): array
    {
        $base = $page->finalUrl ?? $dev['url'];
        $urls = array_map(fn (string $u) => self::normaliseUrl($u, $base), array_merge($dev['urls'], [$dev['url']], $page->finalUrl !== null ? [$page->finalUrl] : []));
        $ids = array_map(fn (string $id) => self::normaliseUrl($id, $base), $dev['ids']);
        $names = array_map(fn (string $n) => self::normaliseName($n), $dev['names']);

        $matches = [];
        foreach ($document->nodes() as $node) {
            if (array_intersect($node['types'], $config->entityTypes) === []) {
                continue;
            }

            $id = $node['id'] !== null ? self::normaliseUrl($node['id'], $base) : null;
            $url = SchemaOrgValues::url($node['data']);
            $name = SchemaOrgValues::name($node['data']);

            if (($id !== null && in_array($id, $ids, true))
                || ($url !== null && in_array(self::normaliseUrl($url, $base), $urls, true))
                || ($name !== null && in_array(self::normaliseName($name), $names, true))) {
                $matches[] = $node;
            }
        }

        return $matches;
    }

    /**
     * Why visible values on the page cannot be concluded from, or null when they can: the page must have
     * settled and every required script must have loaded. Truncated structured data does not affect them.
     */
    private static function visibleIncompleteReason(RenderedPage $page): ?string
    {
        if (! $page->ok) {
            return 'page_failed';
        }
        if (! $page->settled) {
            return 'render_incomplete';
        }
        foreach ($page->requiredScripts as $script) {
            if (($script['loaded'] ?? false) !== true) {
                return 'required_script_missing';
            }
        }

        return null;
    }

    private function syntaxCheck(callable $make, StructuredDataDocument $document, bool $complete, ?string $incomplete): CheckResult
    {
        // A page that never settled may still be writing its blocks, so nothing is concluded from it.
        if (! $complete) {
            return $make(self::RULE_STRUCTURED_SYNTAX, null, CheckResult::OUTCOME_INCONCLUSIVE, ['reason' => $incomplete]);
        }

        $invalid = array_values(array_filter($document->blocks(), fn (array $b) => ! $b['valid'] && ! $b['truncated']));
        if ($invalid !== []) {
            return $make(self::RULE_STRUCTURED_SYNTAX, null, CheckResult::OUTCOME_FAIL, [
                'kind' => 'invalid',
                'severity' => WebsiteFinding::SEVERITY_WARNING,
                'message' => sprintf('%d JSON-LD block(s) on the rendered page cannot be parsed.', count($invalid)),
                'observed' => count($invalid).' invalid',
                'observedOrigin' => 'structured_data:'.$invalid[0]['origin'],
                'evidence' => ['invalid_blocks' => array_map(fn (array $b) => ['index' => $b['index'], 'origin' => $b['origin'], 'error' => $b['error']], $invalid)],
            ]);
        }

        return $make(self::RULE_STRUCTURED_SYNTAX, null, CheckResult::OUTCOME_PASS, [
            'observed' => count($document->blocks()).' valid',
        ]);
    }

    /**
     * @param  list<array<string, mixed>>  $entities
     * @param  array<string, mixed>  $dev
     */
    private function entityCheck(callable $make, StructuredDataDocument $document, array $entities, bool $complete, ?string $incomplete, array $dev): CheckResult
    {
        if (! $complete) {
            return $make(self::RULE_STRUCTURED_ENTITY, null, CheckResult::OUTCOME_INCONCLUSIVE, ['reason' => $incomplete]);
        }

        $evidence = [
            'blocks' => count($document->blocks()),
            'server_blocks' => $document->countByOrigin(StructuredDataDocument::ORIGIN_SERVER),
            'injected_blocks' => $document->countByOrigin(StructuredDataDocument::ORIGIN_INJECTED),
            'modified_blocks' => $document->countByOrigin(StructuredDataDocument::ORIGIN_MODIFIED),
            'node_types' => array_values(array_unique(array_merge(...array_map(fn (array $n) => $n['types'], $document->nodes()) ?: [[]]))),
        ];

        if ($entities === []) {
            return $make(self::RULE_STRUCTURED_ENTITY, null, CheckResult::OUTCOME_FAIL, [
                'kind' => 'missing',
                'severity' => WebsiteFinding::SEVERITY_WARNING,
                'message' => sprintf('No structured data entity for %s was found on the rendered page.', $dev['label']),
                'observed' => 'none',
                'evidence' => $evidence,
            ]);
        }

        return $make(self::RULE_STRUCTURED_ENTITY, null, CheckResult::OUTCOME_PASS, [
            'observed' => count($entities).' matching',
            'observedOrigin' => 'structured_data:'.implode(',', array_unique(array_map(fn (array $e) => $e['origin'], $entities))),
            'evidence' => $evidence + ['matched_paths' => array_map(fn (array $e) => $e['path'], $entities)],
        ]);
    }

    /**
     * @param  list<array<string, mixed>>  $entities
     * @param  array<string, mixed>  $dev
     * @param  array<string, mixed>  $visible
     * @param  array<string, mixed>|null  $calc
     */
    private function structuredPriceCheck(
        callable $make,
        StructuredDataDocument $document,
        array $entities,
        bool $complete,
        ?string $incomplete,
        array $dev,
        DevelopmentMonitorConfig $config,
        array $visible,
        ?array $calc,
        ?string $feedToken,
    ): CheckResult {
        $field = 'offers.lowPrice';

        if (! $complete) {
            return $make(self::RULE_PRICE_STRUCTURED, $field, CheckResult::OUTCOME_INCONCLUSIVE, ['reason' => $incomplete]);
        }
        if ($entities === []) {
            return $make(self::RULE_PRICE_STRUCTURED, $field, CheckResult::OUTCOME_INCONCLUSIVE, ['reason' => 'entity_missing']);
        }

        $stated = [];
        foreach ($entities as $entity) {
            $price = SchemaOrgValues::startingPrice($entity['data'], $document);
            if ($price !== null && $price['basis'] !== 'no_price') {
                $stated[] = $price + ['origin' => $entity['origin'], 'path' => $entity['path']];
            }
        }

        $reference = $this->priceReference($dev, $config, $visible, $calc);
        $evidence = [
            'structured' => array_map(fn (array $s) => [
                'value' => ValueParser::formatMoney($s['pence'], $s['currency'] ?? $config->currency),
                'raw' => is_scalar($s['raw']) ? (string) $s['raw'] : null,
                'currency' => $s['currency'],
                'basis' => $s['basis'],
                'origin' => $s['origin'],
                'path' => $s['path'],
            ], $stated),
            'visible' => $visible['evidence'],
            'calculated' => $calc,
        ];

        $observedOrigin = $stated === [] ? null : 'structured_data:'.implode(',', array_values(array_unique(array_column($stated, 'origin'))));
        $observed = $stated === [] ? 'no price' : implode(' / ', array_values(array_unique(array_map(
            fn (array $s) => ValueParser::formatMoney($s['pence'], $s['currency'] ?? $config->currency) ?? 'invalid ('.(is_scalar($s['raw']) ? (string) $s['raw'] : 'non-scalar').')',
            $stated,
        ))));

        $invalid = array_values(array_filter($stated, fn (array $s) => $s['invalid'] || $s['pence'] === null));
        if ($invalid !== []) {
            return $make(self::RULE_PRICE_STRUCTURED, $field, CheckResult::OUTCOME_FAIL, [
                'kind' => 'invalid',
                'severity' => WebsiteFinding::SEVERITY_WARNING,
                'message' => sprintf('Structured data for %s states a starting price that is not a valid amount.', $dev['label']),
                'observed' => $observed,
                'observedOrigin' => $observedOrigin,
                'evidence' => $evidence,
            ]);
        }

        $wrongCurrency = array_values(array_filter($stated, fn (array $s) => $s['currency'] !== null && $s['currency'] !== $config->currency));
        if ($wrongCurrency !== []) {
            return $make(self::RULE_PRICE_STRUCTURED, $field, CheckResult::OUTCOME_FAIL, [
                'kind' => 'currency',
                'severity' => WebsiteFinding::SEVERITY_ERROR,
                'message' => sprintf('Structured data for %s states its starting price in %s instead of %s.', $dev['label'], $wrongCurrency[0]['currency'], $config->currency),
                'expected' => $config->currency,
                'expectedOrigin' => self::ORIGIN_CONFIGURATION,
                'observed' => $observed,
                'observedOrigin' => $observedOrigin,
                'evidence' => $evidence,
            ]);
        }

        if ($reference['kind'] === 'unknown') {
            return $make(self::RULE_PRICE_STRUCTURED, $field, CheckResult::OUTCOME_INCONCLUSIVE, [
                'reason' => $reference['reason'],
                'observed' => $observed,
                'observedOrigin' => $observedOrigin,
                'evidence' => $evidence,
            ]);
        }

        $usesFeed = $reference['origin'] === self::ORIGIN_PLOT_DATA;
        $verification = $usesFeed ? ['verificationToken' => $feedToken, 'requiredDistinctTokens' => $config->feedSnapshotsRequired] : [];

        if ($reference['kind'] === 'none') {
            if ($stated === []) {
                return $make(self::RULE_PRICE_STRUCTURED, $field, CheckResult::OUTCOME_PASS, [
                    'expected' => 'no price', 'expectedOrigin' => $reference['origin'], 'observed' => $observed, 'evidence' => $evidence,
                ]);
            }

            return $make(self::RULE_PRICE_STRUCTURED, $field, CheckResult::OUTCOME_FAIL, [
                'kind' => 'unexpected',
                'severity' => WebsiteFinding::SEVERITY_WARNING,
                'message' => sprintf('Structured data for %s states a starting price of %s, but %s.', $dev['label'], $observed, $reference['why']),
                'expected' => 'no price',
                'expectedOrigin' => $reference['origin'],
                'observed' => $observed,
                'observedOrigin' => $observedOrigin,
                'evidence' => $evidence,
                ...$verification,
            ]);
        }

        $expected = ValueParser::formatMoney($reference['pence'], $config->currency);

        if ($stated === []) {
            return $make(self::RULE_PRICE_STRUCTURED, $field, CheckResult::OUTCOME_FAIL, [
                'kind' => 'missing',
                'severity' => WebsiteFinding::SEVERITY_WARNING,
                'message' => sprintf('Structured data for %s states no starting price; the %s is %s.', $dev['label'], self::originPhrase($reference['origin']), $expected),
                'expected' => $expected,
                'expectedOrigin' => $reference['origin'],
                'observed' => $observed,
                'evidence' => $evidence,
                ...$verification,
            ]);
        }

        $matching = array_filter($stated, fn (array $s) => abs($s['pence'] - $reference['pence']) <= $config->tolerancePence);

        if (count($matching) === count($stated)) {
            return $make(self::RULE_PRICE_STRUCTURED, $field, CheckResult::OUTCOME_PASS, [
                'expected' => $expected, 'expectedOrigin' => $reference['origin'], 'observed' => $observed, 'observedOrigin' => $observedOrigin, 'evidence' => $evidence,
            ]);
        }

        if ($matching !== []) {
            return $make(self::RULE_PRICE_STRUCTURED, $field, CheckResult::OUTCOME_FAIL, [
                'kind' => 'conflicting',
                'severity' => WebsiteFinding::SEVERITY_WARNING,
                'message' => sprintf('Structured data for %s states conflicting starting prices (%s); the %s is %s.', $dev['label'], $observed, self::originPhrase($reference['origin']), $expected),
                'expected' => $expected,
                'expectedOrigin' => $reference['origin'],
                'observed' => $observed,
                'observedOrigin' => $observedOrigin,
                'evidence' => $evidence,
                ...$verification,
            ]);
        }

        return $make(self::RULE_PRICE_STRUCTURED, $field, CheckResult::OUTCOME_FAIL, [
            'kind' => 'mismatch',
            'severity' => WebsiteFinding::SEVERITY_ERROR,
            'message' => sprintf('Structured data starting price %s for %s differs from the %s %s.', $observed, $dev['label'], self::originPhrase($reference['origin']), $expected),
            'expected' => $expected,
            'expectedOrigin' => $reference['origin'],
            'observed' => $observed,
            'observedOrigin' => $observedOrigin,
            'evidence' => $evidence,
            ...$verification,
        ]);
    }

    /**
     * @param  array<string, mixed>  $visible
     * @param  array<string, mixed>|null  $calc
     */
    private function visiblePriceCheck(callable $make, RenderedPage $page, array $visible, ?array $calc, DevelopmentMonitorConfig $config, ?string $feedToken, PlotFeedEvidence $feed): CheckResult
    {
        $field = 'visible';
        $evidence = [
            'visible' => $visible['evidence'],
            'calculated' => $calc,
            'plot_snapshot_id' => $feed->snapshotId,
            'plot_snapshot_captured_at' => $feed->capturedAt?->toIso8601String(),
            'eligible_statuses' => $config->eligibleStatuses,
        ];

        if (($reason = self::visibleIncompleteReason($page)) !== null) {
            return $make(self::RULE_PRICE_VISIBLE, $field, CheckResult::OUTCOME_INCONCLUSIVE, ['reason' => $reason, 'evidence' => $evidence]);
        }
        if (! in_array($visible['status'], ['ok', 'no_amount'], true)) {
            return $make(self::RULE_PRICE_VISIBLE, $field, CheckResult::OUTCOME_INCONCLUSIVE, ['reason' => $visible['reason'], 'evidence' => $evidence]);
        }
        if ($calc === null || $calc['outcome'] === 'uncertain') {
            return $make(self::RULE_PRICE_VISIBLE, $field, CheckResult::OUTCOME_INCONCLUSIVE, ['reason' => $calc['reason'] ?? PlotFeedEvidence::REASON_UNAVAILABLE, 'evidence' => $evidence]);
        }

        $observed = $visible['status'] === 'ok' ? ValueParser::formatMoney($visible['pence'], $config->currency) : 'no price';
        $label = $make(self::RULE_PRICE_VISIBLE, $field, CheckResult::OUTCOME_PASS)->entityLabel;
        $common = [
            'observed' => $observed,
            'observedOrigin' => self::ORIGIN_VISIBLE,
            'evidence' => $evidence,
            'verificationToken' => $feedToken,
            'requiredDistinctTokens' => $config->feedSnapshotsRequired,
        ];

        if ($calc['outcome'] === 'no_eligible_plots') {
            if ($visible['status'] === 'no_amount') {
                return $make(self::RULE_PRICE_VISIBLE, $field, CheckResult::OUTCOME_PASS, ['expected' => 'no price', 'expectedOrigin' => self::ORIGIN_PLOT_DATA] + $common);
            }
            if ($config->whenNoEligiblePlots === 'skip') {
                return $make(self::RULE_PRICE_VISIBLE, $field, CheckResult::OUTCOME_INCONCLUSIVE, ['reason' => 'not_applicable'] + $common);
            }

            return $this->withPublishingGrace($make, $calc, $field, [
                'kind' => 'unexpected',
                'severity' => WebsiteFinding::SEVERITY_WARNING,
                'message' => sprintf('The website shows a starting price of %s for %s, but WordPress plot data has no published plot with an eligible status.', $observed, $label),
                'expected' => 'no price',
                'expectedOrigin' => self::ORIGIN_PLOT_DATA,
            ] + $common);
        }

        $expected = ValueParser::formatMoney($calc['pence'], $config->currency);

        if ($visible['status'] === 'no_amount') {
            return $this->withPublishingGrace($make, $calc, $field, [
                'kind' => 'missing',
                'severity' => WebsiteFinding::SEVERITY_WARNING,
                'message' => sprintf('The website shows no starting price for %s, but WordPress plot data gives %s.', $label, $expected),
                'expected' => $expected,
                'expectedOrigin' => self::ORIGIN_PLOT_DATA,
            ] + $common);
        }

        if (abs($visible['pence'] - $calc['pence']) <= $config->tolerancePence) {
            return $make(self::RULE_PRICE_VISIBLE, $field, CheckResult::OUTCOME_PASS, ['expected' => $expected, 'expectedOrigin' => self::ORIGIN_PLOT_DATA] + $common);
        }

        return $this->withPublishingGrace($make, $calc, $field, [
            'kind' => 'mismatch',
            'severity' => WebsiteFinding::SEVERITY_ERROR,
            'message' => sprintf('The website starting price %s for %s differs from the lowest published eligible plot price in WordPress, %s.', $observed, $label, $expected),
            'expected' => $expected,
            'expectedOrigin' => self::ORIGIN_PLOT_DATA,
        ] + $common);
    }

    /**
     * A plot changed within the publishing grace period: the page may simply not have caught up.
     *
     * @param  array<string, mixed>  $calc
     * @param  array<string, mixed>  $args
     */
    private function withPublishingGrace(callable $make, array $calc, string $field, array $args): CheckResult
    {
        if ($calc['recent_change'] === true) {
            return $make(self::RULE_PRICE_VISIBLE, $field, CheckResult::OUTCOME_INCONCLUSIVE, [
                'reason' => 'recent_feed_change',
                'expected' => $args['expected'] ?? null,
                'expectedOrigin' => $args['expectedOrigin'] ?? null,
                'observed' => $args['observed'] ?? null,
                'observedOrigin' => $args['observedOrigin'] ?? null,
                'evidence' => $args['evidence'] ?? [],
            ]);
        }

        return $make(self::RULE_PRICE_VISIBLE, $field, CheckResult::OUTCOME_FAIL, $args);
    }

    /**
     * @param  list<array<string, mixed>>  $entities
     * @param  array<string, mixed>  $dev
     * @param  array<string, mixed>  $visible
     */
    private function structuredPostcodeCheck(callable $make, StructuredDataDocument $document, array $entities, bool $complete, ?string $incomplete, array $dev, DevelopmentMonitorConfig $config, array $visible): CheckResult
    {
        $field = 'address.postalCode';

        if (! $complete) {
            return $make(self::RULE_POSTCODE_STRUCTURED, $field, CheckResult::OUTCOME_INCONCLUSIVE, ['reason' => $incomplete]);
        }
        if ($entities === []) {
            return $make(self::RULE_POSTCODE_STRUCTURED, $field, CheckResult::OUTCOME_INCONCLUSIVE, ['reason' => 'entity_missing']);
        }

        $stated = [];
        $origins = [];
        foreach ($entities as $entity) {
            foreach (SchemaOrgValues::postcodes($entity['data'], $document) as $postcode) {
                $stated[$postcode] = true;
                $origins[$entity['origin']] = true;
            }
        }
        $stated = array_keys($stated);

        [$reference, $referenceOrigin] = $visible['status'] === 'ok'
            ? [$visible['postcode'], self::ORIGIN_VISIBLE]
            : [$dev['expected_postcode'], self::ORIGIN_CONFIGURATION];

        $knownRoles = [];
        foreach ($dev['known_postcodes'] as $known) {
            $knownRoles[$known['postcode']] = $known['role'];
        }

        $evidence = [
            'structured' => $stated,
            'visible' => $visible['evidence'],
            'expected_postcode' => $dev['expected_postcode'],
            'known_postcodes' => $dev['known_postcodes'],
        ];
        $observed = $stated === [] ? 'none' : implode(' / ', $stated);
        $observedOrigin = $origins === [] ? null : 'structured_data:'.implode(',', array_keys($origins));

        if ($reference === null) {
            return $make(self::RULE_POSTCODE_STRUCTURED, $field, CheckResult::OUTCOME_INCONCLUSIVE, [
                'reason' => $visible['status'] === 'ok' ? 'no_reference' : ($visible['reason'] ?? 'no_reference'),
                'observed' => $observed,
                'observedOrigin' => $observedOrigin,
                'evidence' => $evidence,
            ]);
        }

        if ($stated === []) {
            if ($dev['expected_postcode'] === null) {
                return $make(self::RULE_POSTCODE_STRUCTURED, $field, CheckResult::OUTCOME_PASS, [
                    'expected' => $reference, 'expectedOrigin' => $referenceOrigin, 'observed' => $observed, 'evidence' => $evidence,
                ]);
            }

            return $make(self::RULE_POSTCODE_STRUCTURED, $field, CheckResult::OUTCOME_FAIL, [
                'kind' => 'missing',
                'severity' => WebsiteFinding::SEVERITY_WARNING,
                'message' => sprintf('Structured data for %s states no postcode; expected %s.', $dev['label'], $reference),
                'expected' => $reference,
                'expectedOrigin' => $referenceOrigin,
                'observed' => $observed,
                'evidence' => $evidence,
            ]);
        }

        $unexplained = array_values(array_filter($stated, fn (string $p) => $p !== $reference && ! isset($knownRoles[$p])));
        if ($unexplained === []) {
            $roles = array_values(array_unique(array_map(fn (string $p) => $p === $reference ? 'development' : $knownRoles[$p], $stated)));

            return $make(self::RULE_POSTCODE_STRUCTURED, $field, CheckResult::OUTCOME_PASS, [
                'expected' => $reference,
                'expectedOrigin' => $referenceOrigin,
                'observed' => $observed,
                'observedOrigin' => $observedOrigin,
                'evidence' => $evidence + ['address_roles' => $roles],
            ]);
        }

        $kind = count($unexplained) < count($stated) ? 'conflicting' : 'mismatch';
        $severity = $this->postcodeSeverity($config, $kind);

        return $make(self::RULE_POSTCODE_STRUCTURED, $field, CheckResult::OUTCOME_FAIL, [
            'kind' => $kind,
            'severity' => $severity,
            'message' => sprintf(
                'Structured data postcode %s for %s differs from the %s %s.%s',
                $observed,
                $dev['label'],
                $referenceOrigin === self::ORIGIN_VISIBLE ? 'postcode shown on the page' : 'configured development postcode',
                $reference,
                $severity === WebsiteFinding::SEVERITY_ERROR ? '' : ' Check whether the two addresses have different roles (for example a sales office).',
            ),
            'expected' => $reference,
            'expectedOrigin' => $referenceOrigin,
            'observed' => $observed,
            'observedOrigin' => $observedOrigin,
            'evidence' => $evidence,
        ]);
    }

    /**
     * @param  array<string, mixed>  $dev
     * @param  array<string, mixed>  $visible
     */
    private function visiblePostcodeCheck(callable $make, RenderedPage $page, array $dev, array $visible): CheckResult
    {
        $field = 'visible';
        $expected = (string) $dev['expected_postcode'];
        $evidence = ['visible' => $visible['evidence'], 'expected_postcode' => $expected, 'known_postcodes' => $dev['known_postcodes']];

        if (($reason = self::visibleIncompleteReason($page)) !== null) {
            return $make(self::RULE_POSTCODE_VISIBLE, $field, CheckResult::OUTCOME_INCONCLUSIVE, ['reason' => $reason, 'evidence' => $evidence]);
        }
        if (! in_array($visible['status'], ['ok', 'ambiguous'], true)) {
            return $make(self::RULE_POSTCODE_VISIBLE, $field, CheckResult::OUTCOME_INCONCLUSIVE, ['reason' => $visible['reason'], 'evidence' => $evidence]);
        }

        $shown = $visible['all'];
        $known = array_column($dev['known_postcodes'], 'postcode');
        if (in_array($expected, $shown, true) && array_diff($shown, [$expected], $known) === []) {
            return $make(self::RULE_POSTCODE_VISIBLE, $field, CheckResult::OUTCOME_PASS, [
                'expected' => $expected, 'expectedOrigin' => self::ORIGIN_CONFIGURATION, 'observed' => implode(' / ', $shown), 'observedOrigin' => self::ORIGIN_VISIBLE, 'evidence' => $evidence,
            ]);
        }

        return $make(self::RULE_POSTCODE_VISIBLE, $field, CheckResult::OUTCOME_FAIL, [
            'kind' => 'mismatch',
            'severity' => WebsiteFinding::SEVERITY_WARNING,
            'message' => sprintf('The postcode shown for %s (%s) differs from the configured development postcode %s.', $dev['label'], implode(' / ', $shown), $expected),
            'expected' => $expected,
            'expectedOrigin' => self::ORIGIN_CONFIGURATION,
            'observed' => implode(' / ', $shown),
            'observedOrigin' => self::ORIGIN_VISIBLE,
            'evidence' => $evidence,
        ]);
    }

    private function postcodeSeverity(DevelopmentMonitorConfig $config, string $kind): string
    {
        return $config->postcodeRolesEquivalent && $kind === 'mismatch'
            ? WebsiteFinding::SEVERITY_ERROR
            : WebsiteFinding::SEVERITY_WARNING;
    }

    /**
     * What the structured price is compared with: the visible price when it can be read, otherwise
     * the plot-data price, otherwise "no price" where the development is not selling.
     *
     * @param  array<string, mixed>  $dev
     * @param  array<string, mixed>  $visible
     * @param  array<string, mixed>|null  $calc
     * @return array{kind: string, pence?: int, origin?: string, why?: string, reason?: string}
     */
    private function priceReference(array $dev, DevelopmentMonitorConfig $config, array $visible, ?array $calc): array
    {
        if ($dev['lifecycle'] !== DevelopmentMonitorConfig::LIFECYCLE_SELLING) {
            return ['kind' => 'none', 'origin' => self::ORIGIN_LIFECYCLE, 'why' => 'the development is configured as '.str_replace('_', ' ', $dev['lifecycle'])];
        }

        if ($visible['status'] === 'ok') {
            return ['kind' => 'price', 'pence' => $visible['pence'], 'origin' => self::ORIGIN_VISIBLE];
        }

        if ($visible['status'] === 'no_amount') {
            return ['kind' => 'none', 'origin' => self::ORIGIN_VISIBLE, 'why' => 'the page shows no starting price'];
        }

        if ($calc !== null && $calc['outcome'] === 'price' && $calc['recent_change'] !== true) {
            return ['kind' => 'price', 'pence' => $calc['pence'], 'origin' => self::ORIGIN_PLOT_DATA];
        }

        if ($calc !== null && $calc['outcome'] === 'no_eligible_plots' && $calc['recent_change'] !== true && $config->whenNoEligiblePlots === 'expect_no_price') {
            return ['kind' => 'none', 'origin' => self::ORIGIN_PLOT_DATA, 'why' => 'WordPress plot data has no published plot with an eligible status'];
        }

        $reason = $visible['status'] === 'not_configured'
            ? ($calc['reason'] ?? ($calc !== null && $calc['recent_change'] ? 'recent_feed_change' : 'no_reference'))
            : $visible['reason'];

        return ['kind' => 'unknown', 'reason' => $reason ?? 'no_reference'];
    }

    /**
     * @param  array<string, mixed>  $dev
     * @return array{status: string, reason: string|null, pence: int|null, evidence: array<string, mixed>}
     */
    private function visiblePrice(RenderedPage $page, array $dev): array
    {
        $selector = $dev['selectors']['starting_price'] ?? null;
        if ($selector === null) {
            return ['status' => 'not_configured', 'reason' => 'selector_not_configured', 'pence' => null, 'evidence' => null];
        }

        [$texts, $status, $reason, $evidence] = $this->visibleTexts($page, 'starting_price', $selector['selector']);
        if ($status !== 'ok') {
            return ['status' => $status, 'reason' => $reason, 'pence' => null, 'evidence' => $evidence];
        }

        $amounts = [];
        foreach ($texts as $text) {
            foreach (ValueParser::moneyInText($text) as $amount) {
                $amounts[] = $amount['pence'];
            }
        }
        $distinct = array_values(array_unique($amounts));
        $evidence['amounts'] = array_map(fn (int $p) => ValueParser::formatMoney($p), $distinct);

        if ($distinct === []) {
            return ['status' => 'no_amount', 'reason' => null, 'pence' => null, 'evidence' => $evidence];
        }

        $pence = match (true) {
            count($distinct) === 1 => $distinct[0],
            $selector['pick'] === 'first' => $distinct[0],
            $selector['pick'] === 'lowest' => min($distinct),
            default => null,
        };

        if ($pence === null) {
            return ['status' => 'ambiguous', 'reason' => 'value_ambiguous', 'pence' => null, 'evidence' => $evidence];
        }

        $original = $page->originalExtract('starting_price');
        $evidence['in_server_html'] = $original !== null && array_filter(
            (array) ($original['matches'] ?? []),
            fn (array $m) => in_array($pence, array_column(ValueParser::moneyInText((string) ($m['text'] ?? '')), 'pence'), true),
        ) !== [];

        return ['status' => 'ok', 'reason' => null, 'pence' => $pence, 'evidence' => $evidence];
    }

    /**
     * @param  array<string, mixed>  $dev
     * @return array{status: string, reason: string|null, postcode: string|null, all: list<string>, evidence: array<string, mixed>|null}
     */
    private function visiblePostcode(RenderedPage $page, array $dev): array
    {
        $selector = $dev['selectors']['postcode'] ?? null;
        if ($selector === null) {
            return ['status' => 'not_configured', 'reason' => 'selector_not_configured', 'postcode' => null, 'all' => [], 'evidence' => null];
        }

        [$texts, $status, $reason, $evidence] = $this->visibleTexts($page, 'postcode', $selector['selector']);
        if ($status !== 'ok') {
            return ['status' => $status, 'reason' => $reason, 'postcode' => null, 'all' => [], 'evidence' => $evidence];
        }

        $postcodes = [];
        foreach ($texts as $text) {
            foreach (ValueParser::postcodesInText($text) as $postcode) {
                $postcodes[$postcode] = true;
            }
        }
        $postcodes = array_keys($postcodes);
        $evidence['postcodes'] = $postcodes;

        return match (count($postcodes)) {
            0 => ['status' => 'no_amount', 'reason' => 'value_unparseable', 'postcode' => null, 'all' => [], 'evidence' => $evidence],
            1 => ['status' => 'ok', 'reason' => null, 'postcode' => $postcodes[0], 'all' => $postcodes, 'evidence' => $evidence],
            default => ['status' => 'ambiguous', 'reason' => 'value_ambiguous', 'postcode' => null, 'all' => $postcodes, 'evidence' => $evidence],
        };
    }

    /**
     * Visible text of the elements a selector matched. Hidden elements are ignored.
     *
     * @return array{0: list<string>, 1: string, 2: string|null, 3: array<string, mixed>}
     */
    private function visibleTexts(RenderedPage $page, string $name, string $selector): array
    {
        $extract = $page->renderedExtract($name);
        $evidence = ['selector' => $selector, 'matched' => (int) ($extract['total'] ?? 0), 'texts' => []];

        if ($extract === null) {
            return [[], 'not_found', 'selector_not_found', $evidence];
        }
        if (($extract['invalid'] ?? false) === true) {
            return [[], 'invalid_selector', 'selector_invalid', $evidence];
        }

        // The browser keeps a limited number of matches and characters. A value beyond those limits could
        // be the one that disagrees, so a clipped extract is never compared.
        $kept = (array) ($extract['matches'] ?? []);
        if ((int) ($extract['total'] ?? 0) > count($kept)
            || array_filter($kept, fn ($m) => is_array($m) && ($m['clipped'] ?? false) === true) !== []) {
            return [[], 'truncated', 'value_truncated', $evidence];
        }

        $texts = [];
        foreach ($kept as $match) {
            if (($match['visible'] ?? true) === false) {
                continue;
            }
            $text = trim((string) ($match['text'] ?? ''));
            if ($text !== '') {
                $texts[] = $text;
            }
        }
        $evidence['texts'] = array_map(fn (string $t) => mb_substr($t, 0, 200), $texts);

        if ($texts === []) {
            return [[], 'not_found', 'selector_not_found', $evidence];
        }

        return [$texts, 'ok', null, $evidence];
    }

    private static function originPhrase(?string $origin): string
    {
        return match ($origin) {
            self::ORIGIN_VISIBLE => 'visible website price',
            self::ORIGIN_PLOT_DATA => 'lowest published eligible plot price in WordPress',
            default => 'expected price',
        };
    }

    private static function normaliseName(string $name): string
    {
        $decoded = html_entity_decode($name, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $decoded) ?? $decoded), 'UTF-8');
    }

    private static function normaliseUrl(string $url, string $base): string
    {
        $url = trim($url);
        $baseParts = parse_url($base) ?: [];
        $origin = strtolower(($baseParts['scheme'] ?? 'https').'://'.($baseParts['host'] ?? '')).(isset($baseParts['port']) ? ':'.$baseParts['port'] : '');

        if (str_starts_with($url, '#')) {
            $url = $origin.($baseParts['path'] ?? '/').(isset($baseParts['query']) ? '?'.$baseParts['query'] : '').$url;
        } elseif (str_starts_with($url, '?')) {
            $url = $origin.($baseParts['path'] ?? '/').$url;
        } elseif (str_starts_with($url, '/')) {
            $url = $origin.$url;
        }

        $parts = parse_url($url);
        if ($parts === false || ! isset($parts['host'])) {
            return strtolower($url);
        }

        $path = rtrim($parts['path'] ?? '', '/');
        $fragment = isset($parts['fragment']) && $parts['fragment'] !== '' ? '#'.$parts['fragment'] : '';

        // The query can identify the page (for example ?id=2), so it is kept, in a stable order. Only
        // campaign and click-tracking parameters, which never identify anything, are dropped.
        $query = '';
        if (isset($parts['query']) && $parts['query'] !== '') {
            $pairs = [];
            foreach (explode('&', $parts['query']) as $pair) {
                $name = strtolower(urldecode(explode('=', $pair, 2)[0]));
                if ($pair === '' || str_starts_with($name, 'utm_') || in_array($name, ['gclid', 'fbclid', 'msclkid'], true)) {
                    continue;
                }
                $pairs[] = $pair;
            }
            sort($pairs);
            $query = $pairs !== [] ? '?'.implode('&', $pairs) : '';
        }

        return strtolower($parts['host']).(isset($parts['port']) ? ':'.$parts['port'] : '').$path.$query.$fragment;
    }
}
