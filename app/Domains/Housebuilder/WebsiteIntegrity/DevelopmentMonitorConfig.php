<?php

namespace App\Domains\Housebuilder\WebsiteIntegrity;

use App\Core\Services\WebsiteIntegrity\ValueParser;
use Illuminate\Support\Carbon;

/**
 * Validated, normalised configuration for monitoring housebuilder development pages. The raw JSON
 * is private operator data; docs/examples/website-integrity.example.json shows the shape with
 * synthetic values.
 */
final class DevelopmentMonitorConfig
{
    public const CALCULATION_MIN_ELIGIBLE_PLOT_PRICE = 'min_eligible_plot_price';

    public const CALCULATION_NONE = 'none';

    public const LIFECYCLE_SELLING = 'selling';

    public const LIFECYCLE_COMING_SOON = 'coming_soon';

    public const LIFECYCLE_SOLD_OUT = 'sold_out';

    /** @var list<string> */
    public const LIFECYCLES = [self::LIFECYCLE_SELLING, self::LIFECYCLE_COMING_SOON, self::LIFECYCLE_SOLD_OUT];

    /** @var list<string> */
    public const DEFAULT_ENTITY_TYPES = [
        'place', 'residence', 'apartmentcomplex', 'gatedresidencecommunity', 'accommodation',
        'house', 'singlefamilyresidence', 'product', 'realestatelisting',
    ];

    /** @var list<string> Selector names the checks read. */
    public const SELECTOR_NAMES = ['starting_price', 'postcode'];

    /** @var list<string> */
    public const PICKS = ['single', 'first', 'lowest'];

    /** @var list<string> */
    public readonly array $allowedHosts;

    /** @var list<string> */
    public readonly array $allowedScriptHosts;

    /** @var list<string> */
    public readonly array $requiredScripts;

    /** @var list<string> */
    public readonly array $blockedUrlPatterns;

    public readonly string $currency;

    public readonly string $calculation;

    /** @var list<string> */
    public readonly array $eligibleStatuses;

    /** @var list<string> */
    public readonly array $excludedStatuses;

    public readonly string $whenNoEligiblePlots;

    public readonly string $missingPricePolicy;

    public readonly int $maxFeedAgeHours;

    public readonly int $publishingGraceMinutes;

    public readonly int $tolerancePence;

    public readonly int $feedPageCap;

    public readonly bool $postcodeRolesEquivalent;

    /** @var list<string> */
    public readonly array $entityTypes;

    public readonly int $recheckDelaySeconds;

    public readonly int $feedSnapshotsRequired;

    /** @var array<string, array{key: string, label: string, url: string, lifecycle: string, feed_labels: list<string>, feed_url_prefixes: list<string>, ids: list<string>, names: list<string>, urls: list<string>, expected_postcode: string|null, known_postcodes: list<array{role: string, postcode: string}>, selectors: array<string, array{selector: string, pick: string}>}> */
    public readonly array $developments;

    /** @var list<array{entity: string, rule: string, reason: string, observed: string|null, until: string|null}> */
    public readonly array $exceptions;

    /**
     * @param  array<string, mixed>  $config  Must already pass {@see self::validate()}.
     */
    public function __construct(array $config)
    {
        $site = (array) ($config['site'] ?? []);
        $this->allowedHosts = self::hosts($site['allowed_hosts'] ?? []);
        $this->allowedScriptHosts = self::hosts($site['allowed_script_hosts'] ?? []);
        $this->requiredScripts = self::strings($site['required_scripts'] ?? []);
        $this->blockedUrlPatterns = array_map('strtolower', self::strings($site['blocked_url_patterns'] ?? []));
        $this->currency = strtoupper((string) ($site['currency'] ?? 'GBP'));

        $price = (array) ($config['starting_price'] ?? []);
        $this->calculation = (string) ($price['calculation'] ?? self::CALCULATION_MIN_ELIGIBLE_PLOT_PRICE);
        $this->eligibleStatuses = array_map('strtolower', self::strings($price['eligible_statuses'] ?? ['available']));
        $this->excludedStatuses = array_map('strtolower', self::strings($price['excluded_statuses'] ?? ['reserved', 'sold', 'coming_soon']));
        $this->whenNoEligiblePlots = (string) ($price['when_no_eligible_plots'] ?? 'expect_no_price');
        $this->missingPricePolicy = (string) ($price['missing_price_policy'] ?? 'uncertain');
        $this->maxFeedAgeHours = max(1, (int) ($price['max_feed_age_hours'] ?? 2));
        $this->publishingGraceMinutes = max(0, (int) ($price['publishing_grace_minutes'] ?? 90));
        $this->tolerancePence = max(0, (int) round(((float) ($price['tolerance'] ?? 0)) * 100));
        $this->feedPageCap = max(1, (int) ($price['feed_page_cap'] ?? 500));

        $postcode = (array) ($config['postcode'] ?? []);
        $this->postcodeRolesEquivalent = ($postcode['roles_equivalent'] ?? false) === true;

        $structured = (array) ($config['structured_data'] ?? []);
        $types = array_map('strtolower', self::strings($structured['entity_types'] ?? []));
        $this->entityTypes = $types !== [] ? $types : self::DEFAULT_ENTITY_TYPES;

        $verification = (array) ($config['verification'] ?? []);
        $this->recheckDelaySeconds = max(0, min(900, (int) ($verification['recheck_delay_seconds'] ?? 120)));
        $this->feedSnapshotsRequired = max(1, min(5, (int) ($verification['feed_snapshots_required'] ?? 2)));

        $defaultSelectors = self::selectors((array) ($config['selectors'] ?? []));

        $developments = [];
        foreach ((array) ($config['developments'] ?? []) as $dev) {
            $dev = (array) $dev;
            $key = (string) $dev['key'];
            $sd = (array) ($dev['structured_data'] ?? []);
            $developments[$key] = [
                'key' => $key,
                'label' => trim((string) $dev['label']),
                'url' => trim((string) $dev['url']),
                'lifecycle' => (string) ($dev['lifecycle'] ?? self::LIFECYCLE_SELLING),
                'feed_labels' => self::strings($dev['feed_labels'] ?? []),
                'feed_url_prefixes' => self::strings($dev['feed_url_prefixes'] ?? []),
                'ids' => self::strings($sd['ids'] ?? []),
                'names' => self::strings($sd['names'] ?? [trim((string) $dev['label'])]),
                'urls' => self::strings($sd['urls'] ?? []),
                'expected_postcode' => ValueParser::postcode($dev['expected_postcode'] ?? null),
                'known_postcodes' => array_values(array_map(fn ($k) => [
                    'role' => trim((string) ((array) $k)['role']),
                    'postcode' => (string) ValueParser::postcode(((array) $k)['postcode'] ?? null),
                ], (array) ($dev['known_postcodes'] ?? []))),
                'selectors' => array_replace($defaultSelectors, self::selectors((array) ($dev['selectors'] ?? []))),
            ];
        }
        $this->developments = $developments;

        $exceptions = [];
        foreach ((array) ($config['exceptions'] ?? []) as $exception) {
            $exception = (array) $exception;
            $exceptions[] = [
                'entity' => (string) ($exception['development'] ?? $exception['entity'] ?? ''),
                'rule' => (string) $exception['rule'],
                'reason' => trim((string) $exception['reason']),
                'observed' => isset($exception['observed']) && is_string($exception['observed']) ? trim($exception['observed']) : null,
                'until' => isset($exception['until']) && is_string($exception['until']) ? $exception['until'] : null,
            ];
        }
        $this->exceptions = $exceptions;
    }

    /**
     * @param  array<string, mixed>  $config
     * @return list<string>
     */
    public static function validate(array $config, int $maxPages = 60): array
    {
        $errors = [];

        if (($config['version'] ?? null) !== 1) {
            $errors[] = 'version must be 1.';
        }

        if (isset($config['profile']) && $config['profile'] !== HousebuilderDevelopmentCheckSuite::PROFILE) {
            $errors[] = 'profile must be "'.HousebuilderDevelopmentCheckSuite::PROFILE.'".';
        }

        $site = $config['site'] ?? null;
        if (! is_array($site)) {
            $errors[] = 'site is required.';
            $site = [];
        }

        $hosts = $site['allowed_hosts'] ?? null;
        if (! is_array($hosts) || $hosts === [] || ! self::allValidHosts($hosts)) {
            $errors[] = 'site.allowed_hosts must list one or more host names (no scheme, path or port).';
        }
        if (isset($site['allowed_script_hosts']) && (! is_array($site['allowed_script_hosts']) || ! self::allValidHosts($site['allowed_script_hosts']))) {
            $errors[] = 'site.allowed_script_hosts must list host names.';
        }
        $allHosts = array_merge(self::hosts(is_array($hosts) ? $hosts : []), self::hosts(is_array($site['allowed_script_hosts'] ?? null) ? $site['allowed_script_hosts'] : []));
        foreach ((array) ($site['required_scripts'] ?? []) as $script) {
            if (! is_string($script) || ! self::validUrl($script, $allHosts)) {
                $errors[] = 'site.required_scripts entries must be http(s) URLs on an allowed host.';
                break;
            }
        }
        if (isset($site['blocked_url_patterns']) && ! self::isStringList($site['blocked_url_patterns'])) {
            $errors[] = 'site.blocked_url_patterns must be a list of strings.';
        }
        if (isset($site['currency']) && (! is_string($site['currency']) || preg_match('/^[A-Za-z]{3}$/', $site['currency']) !== 1)) {
            $errors[] = 'site.currency must be a three-letter currency code.';
        }

        $price = (array) ($config['starting_price'] ?? []);
        if (isset($price['calculation']) && ! in_array($price['calculation'], [self::CALCULATION_MIN_ELIGIBLE_PLOT_PRICE, self::CALCULATION_NONE], true)) {
            $errors[] = 'starting_price.calculation must be "min_eligible_plot_price" or "none".';
        }
        foreach (['eligible_statuses', 'excluded_statuses'] as $list) {
            if (isset($price[$list]) && (! self::isStringList($price[$list]) || ($list === 'eligible_statuses' && $price[$list] === []))) {
                $errors[] = "starting_price.{$list} must be a list of status values.";
            }
        }
        if (isset($price['when_no_eligible_plots']) && ! in_array($price['when_no_eligible_plots'], ['expect_no_price', 'skip'], true)) {
            $errors[] = 'starting_price.when_no_eligible_plots must be "expect_no_price" or "skip".';
        }
        if (isset($price['missing_price_policy']) && ! in_array($price['missing_price_policy'], ['uncertain', 'ignore'], true)) {
            $errors[] = 'starting_price.missing_price_policy must be "uncertain" or "ignore".';
        }
        foreach (['max_feed_age_hours', 'publishing_grace_minutes', 'tolerance', 'feed_page_cap'] as $number) {
            if (isset($price[$number]) && (! is_numeric($price[$number]) || $price[$number] < 0)) {
                $errors[] = "starting_price.{$number} must be a non-negative number.";
            }
        }

        foreach (['recheck_delay_seconds', 'feed_snapshots_required'] as $number) {
            if (isset($config['verification'][$number]) && (! is_int($config['verification'][$number]) || $config['verification'][$number] < 0)) {
                $errors[] = "verification.{$number} must be a non-negative integer.";
            }
        }

        if (isset($config['structured_data']['entity_types']) && ! self::isStringList($config['structured_data']['entity_types'])) {
            $errors[] = 'structured_data.entity_types must be a list of schema.org type names.';
        }

        $errors = array_merge($errors, self::selectorErrors($config['selectors'] ?? [], 'selectors'));

        $developments = $config['developments'] ?? null;
        $keys = [];
        if (! is_array($developments) || $developments === [] || ! array_is_list($developments)) {
            $errors[] = 'developments must list at least one development.';
            $developments = [];
        } elseif (count($developments) > $maxPages) {
            $errors[] = "developments lists ".count($developments)." pages; the limit is {$maxPages} (WEBSITE_INTEGRITY_MAX_PAGES).";
        }

        foreach ($developments as $i => $dev) {
            $at = "developments[{$i}]";
            if (! is_array($dev)) {
                $errors[] = "{$at} must be an object.";

                continue;
            }
            $key = $dev['key'] ?? null;
            if (! is_string($key) || preg_match('/^[a-z0-9][a-z0-9_-]{0,79}$/', $key) !== 1) {
                $errors[] = "{$at}.key must be a lowercase slug (letters, digits, - and _).";
            } elseif (in_array($key, $keys, true)) {
                $errors[] = "{$at}.key '{$key}' is duplicated.";
            } else {
                $keys[] = $key;
            }
            if (! is_string($dev['label'] ?? null) || trim($dev['label']) === '') {
                $errors[] = "{$at}.label is required.";
            }
            if (! is_string($dev['url'] ?? null) || ! self::validUrl($dev['url'], self::hosts(is_array($hosts) ? $hosts : []))) {
                $errors[] = "{$at}.url must be an http(s) URL on one of site.allowed_hosts.";
            }
            if (isset($dev['lifecycle']) && ! in_array($dev['lifecycle'], self::LIFECYCLES, true)) {
                $errors[] = "{$at}.lifecycle must be one of: ".implode(', ', self::LIFECYCLES).'.';
            }
            foreach (['feed_labels', 'feed_url_prefixes'] as $list) {
                if (isset($dev[$list]) && ! self::isStringList($dev[$list])) {
                    $errors[] = "{$at}.{$list} must be a list of strings.";
                }
            }
            foreach (['ids', 'names', 'urls'] as $list) {
                if (isset($dev['structured_data'][$list]) && ! self::isStringList($dev['structured_data'][$list])) {
                    $errors[] = "{$at}.structured_data.{$list} must be a list of strings.";
                }
            }
            if (isset($dev['expected_postcode']) && ValueParser::postcode($dev['expected_postcode']) === null) {
                $errors[] = "{$at}.expected_postcode must be a full UK postcode.";
            }
            foreach ((array) ($dev['known_postcodes'] ?? []) as $known) {
                if (! is_array($known) || ! is_string($known['role'] ?? null) || trim($known['role']) === ''
                    || ValueParser::postcode($known['postcode'] ?? null) === null) {
                    $errors[] = "{$at}.known_postcodes entries need a role and a full UK postcode.";
                    break;
                }
            }
            $errors = array_merge($errors, self::selectorErrors($dev['selectors'] ?? [], "{$at}.selectors"));
        }

        foreach ((array) ($config['exceptions'] ?? []) as $i => $exception) {
            $at = "exceptions[{$i}]";
            if (! is_array($exception)) {
                $errors[] = "{$at} must be an object.";

                continue;
            }
            $entity = $exception['development'] ?? $exception['entity'] ?? null;
            if (! is_string($entity) || ! in_array($entity, $keys, true)) {
                $errors[] = "{$at}.development must name a configured development key.";
            }
            if (! in_array($exception['rule'] ?? null, HousebuilderDevelopmentCheckSuite::RULES, true)) {
                $errors[] = "{$at}.rule must be one of: ".implode(', ', HousebuilderDevelopmentCheckSuite::RULES).'.';
            }
            if (! is_string($exception['reason'] ?? null) || trim($exception['reason']) === '') {
                $errors[] = "{$at}.reason is required: say why the difference is intentional.";
            }
            if (isset($exception['until']) && (! is_string($exception['until']) || ! self::validDate($exception['until']))) {
                $errors[] = "{$at}.until must be a date (YYYY-MM-DD).";
            }
        }

        return $errors;
    }

    /**
     * @return array{key: string, label: string, url: string, lifecycle: string, feed_labels: list<string>, feed_url_prefixes: list<string>, ids: list<string>, names: list<string>, urls: list<string>, expected_postcode: string|null, known_postcodes: list<array{role: string, postcode: string}>, selectors: array<string, array{selector: string, pick: string}>}|null
     */
    public function development(string $key): ?array
    {
        return $this->developments[$key] ?? null;
    }

    public function calculates(): bool
    {
        return $this->calculation === self::CALCULATION_MIN_ELIGIBLE_PLOT_PRICE;
    }

    /**
     * @param  array<string, mixed>  $selectors
     * @return array<string, array{selector: string, pick: string}>
     */
    private static function selectors(array $selectors): array
    {
        $out = [];
        foreach (self::SELECTOR_NAMES as $name) {
            $value = $selectors[$name] ?? null;
            if (is_string($value) && trim($value) !== '') {
                $out[$name] = ['selector' => trim($value), 'pick' => 'single'];
            } elseif (is_array($value) && is_string($value['selector'] ?? null) && trim($value['selector']) !== '') {
                $out[$name] = ['selector' => trim($value['selector']), 'pick' => in_array($value['pick'] ?? null, self::PICKS, true) ? $value['pick'] : 'single'];
            }
        }

        return $out;
    }

    /**
     * @return list<string>
     */
    private static function selectorErrors(mixed $selectors, string $at): array
    {
        if ($selectors === [] || $selectors === null) {
            return [];
        }
        if (! is_array($selectors)) {
            return ["{$at} must be an object."];
        }

        $errors = [];
        foreach ($selectors as $name => $value) {
            if (! in_array($name, self::SELECTOR_NAMES, true)) {
                $errors[] = "{$at}.{$name} is not a known selector (".implode(', ', self::SELECTOR_NAMES).').';

                continue;
            }
            $selector = is_array($value) ? ($value['selector'] ?? null) : $value;
            if (! is_string($selector) || trim($selector) === '' || strlen($selector) > 300) {
                $errors[] = "{$at}.{$name} must be a CSS selector of up to 300 characters.";
            }
            if (is_array($value) && isset($value['pick']) && ! in_array($value['pick'], self::PICKS, true)) {
                $errors[] = "{$at}.{$name}.pick must be one of: ".implode(', ', self::PICKS).'.';
            }
        }

        return $errors;
    }

    /**
     * @return list<string>
     */
    private static function strings(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        return array_values(array_filter(array_map(
            fn ($v) => is_string($v) ? trim($v) : '',
            $value,
        ), fn (string $v) => $v !== ''));
    }

    /**
     * @return list<string>
     */
    private static function hosts(mixed $value): array
    {
        return array_values(array_unique(array_map('strtolower', self::strings($value))));
    }

    private static function isStringList(mixed $value): bool
    {
        return is_array($value) && array_is_list($value) && array_filter($value, fn ($v) => ! is_string($v)) === [];
    }

    /**
     * @param  array<int, mixed>  $hosts
     */
    private static function allValidHosts(array $hosts): bool
    {
        foreach ($hosts as $host) {
            if (! is_string($host) || preg_match('/^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)*$/i', trim($host)) !== 1) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  list<string>  $hosts
     */
    private static function validUrl(string $url, array $hosts): bool
    {
        $parts = parse_url(trim($url));
        if ($parts === false || ! in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)) {
            return false;
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }

        return in_array(strtolower((string) ($parts['host'] ?? '')), $hosts, true);
    }

    private static function validDate(string $date): bool
    {
        try {
            return Carbon::createFromFormat('!Y-m-d', $date)?->format('Y-m-d') === $date;
        } catch (\Throwable) {
            return false;
        }
    }
}
