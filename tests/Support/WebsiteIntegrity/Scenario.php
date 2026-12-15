<?php

namespace Tests\Support\WebsiteIntegrity;

use App\Core\Models\DatasetComparisonRun;
use App\Core\Models\DatasetSnapshot;
use App\Core\Models\MonitoredSource;
use App\Core\Models\WebsiteFinding;
use App\Core\Models\WebsiteInspectionRun;
use App\Core\Models\WebsiteMonitor;
use App\Core\Services\WebsiteIntegrity\PageRenderer;
use App\Core\Services\WebsiteIntegrity\RenderedPage;
use App\Core\Services\WebsiteIntegrity\WebsiteInspectionService;

/**
 * Synthetic website integrity scenarios. Every name, address, postcode and price here is invented:
 * "Example Homes" on example.test with ZZ postcodes.
 */
final class Scenario
{
    public const HOST = 'homes.example.test';

    public const GTM = 'https://tags.example.test/gtm.js';

    public static function source(string $key = 'example-homes', string $name = 'Example Homes'): MonitoredSource
    {
        return MonitoredSource::create([
            'key' => $key,
            'name' => $name,
            'endpoint_url' => 'https://'.self::HOST.'/wp-json/contextualwp-housebuilder/v1/plots',
            'http_pagination_mode' => 'page',
            'http_per_page' => 500,
            'http_max_pages' => 20,
        ]);
    }

    /**
     * @param  list<array<string, mixed>>  $plots
     */
    public static function snapshot(MonitoredSource $source, array $plots, int $minutesAgo = 10): DatasetSnapshot
    {
        $snapshot = DatasetSnapshot::create([
            'source_id' => $source->id,
            'payload' => $plots,
            'captured_at' => now()->subMinutes($minutesAgo),
        ]);

        DatasetComparisonRun::create([
            'source_id' => $source->id,
            'current_snapshot_id' => $snapshot->id,
            'previous_snapshot_id' => null,
            'status' => 'completed',
            'summary' => ['added' => 0, 'removed' => 0, 'changed' => 0, 'unchanged' => count($plots)],
            'started_at' => now()->subMinutes($minutesAgo),
            'finished_at' => now()->subMinutes($minutesAgo),
        ]);

        return $snapshot;
    }

    /**
     * @return array<string, mixed>
     */
    public static function plot(string $id, string $development, string $status, int|string|null $price, int $updatedDaysAgo = 3): array
    {
        return [
            'id' => 'plot-'.$id,
            'wp_id' => (int) preg_replace('/\D/', '', $id),
            'title' => 'Plot '.$id,
            'status' => $status,
            'price' => $price,
            'development' => $development,
            'url' => 'https://'.self::HOST.'/plots/'.$id.'/',
            'last_updated' => now()->subDays($updatedDaysAgo)->toIso8601String(),
        ];
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    public static function development(string $key, string $label, array $overrides = []): array
    {
        return array_replace_recursive([
            'key' => $key,
            'label' => $label,
            'url' => 'https://'.self::HOST.'/developments/'.$key.'/',
            'feed_labels' => [$label],
            'structured_data' => ['ids' => ['#'.$key]],
        ], $overrides);
    }

    /**
     * @param  list<array<string, mixed>>  $developments
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    public static function config(array $developments, array $overrides = []): array
    {
        return array_replace_recursive([
            'version' => 1,
            'profile' => 'housebuilder_developments',
            'site' => [
                'allowed_hosts' => [self::HOST],
                'allowed_script_hosts' => ['tags.example.test'],
                'required_scripts' => [self::GTM],
                'currency' => 'GBP',
            ],
            'selectors' => ['starting_price' => '.development-price', 'postcode' => '.development-address'],
            'starting_price' => [
                'calculation' => 'min_eligible_plot_price',
                'eligible_statuses' => ['available'],
                'excluded_statuses' => ['reserved', 'sold', 'coming_soon'],
                'max_feed_age_hours' => 2,
                'publishing_grace_minutes' => 90,
            ],
            'verification' => ['recheck_delay_seconds' => 120, 'feed_snapshots_required' => 2],
            'developments' => $developments,
        ], $overrides);
    }

    /**
     * @param  array<string, mixed>  $config
     */
    public static function monitor(MonitoredSource $source, array $config, string $mode = WebsiteMonitor::MODE_REPORT, bool $enabled = true): WebsiteMonitor
    {
        return WebsiteMonitor::create([
            'monitored_source_id' => $source->id,
            'enabled' => $enabled,
            'mode' => $mode,
            'config' => $config,
            'config_hash' => hash('sha256', (string) json_encode($config)),
        ]);
    }

    public static function renderer(): FakePageRenderer
    {
        $renderer = new FakePageRenderer;
        app()->instance(PageRenderer::class, $renderer);

        return $renderer;
    }

    /**
     * @param  array<string, mixed>  $options
     */
    public static function inspect(WebsiteMonitor $monitor, array $options = []): WebsiteInspectionRun
    {
        return app(WebsiteInspectionService::class)->inspect($monitor->fresh(['monitoredSource']), $options);
    }

    /**
     * A development entity as a schema.org node.
     *
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    public static function entity(string $key, string $name, int|string|null $lowPrice, ?string $postcode = null, array $extra = []): array
    {
        $node = ['@context' => 'https://schema.org', '@type' => 'Residence', '@id' => '#'.$key, 'name' => $name];
        if ($postcode !== null) {
            $node['address'] = ['@type' => 'PostalAddress', 'streetAddress' => '1 Example Lane', 'postalCode' => $postcode];
        }
        if ($lowPrice !== null) {
            $node['offers'] = ['@type' => 'AggregateOffer', 'lowPrice' => $lowPrice, 'priceCurrency' => 'GBP'];
        }

        return array_replace($node, $extra);
    }

    /**
     * A rendered page.
     *
     * @param  list<array<string, mixed>|string>  $original  JSON-LD in the server HTML (arrays are encoded).
     * @param  list<array<string, mixed>|string>|null  $rendered  JSON-LD after scripts ran; null means the same as $original.
     * @param  array<string, list<string>|string|null>  $visible  Selector name => visible text(s); null means no match.
     */
    public static function page(
        string $key,
        array $original = [],
        ?array $rendered = null,
        array $visible = [],
        bool $settled = true,
        bool $gtmLoaded = true,
        ?string $finalUrl = null,
    ): RenderedPage {
        $encode = fn (array $blocks) => array_map(function ($b) {
            $text = is_string($b) ? $b : (string) json_encode($b, JSON_UNESCAPED_SLASHES);

            return ['text' => $text, 'bytes' => strlen($text), 'truncated' => false, 'in_head' => true];
        }, $blocks);

        $extracts = [];
        $originalExtracts = [];
        foreach ($visible as $name => $texts) {
            $list = $texts === null ? [] : (array) $texts;
            $extracts[$name] = [
                'selector' => '.'.$name,
                'total' => count($list),
                'matches' => array_map(fn (string $t) => ['text' => $t, 'visible' => true], $list),
            ];
            $originalExtracts[$name] = [
                'selector' => '.'.$name,
                'total' => count($list),
                'matches' => array_map(fn (string $t) => ['text' => $t, 'visible' => null], $list),
            ];
        }

        $url = 'https://'.self::HOST.'/developments/'.$key.'/';

        return new RenderedPage(
            key: $key,
            url: $url,
            ok: true,
            finalUrl: $finalUrl ?? $url,
            status: 200,
            settled: $settled,
            original: ['sha256' => str_repeat('a', 64), 'bytes' => 1000, 'jsonld' => $encode($original), 'jsonld_total' => count($original), 'extracts' => $originalExtracts],
            rendered: ['sha256' => str_repeat('b', 64), 'bytes' => 1200, 'jsonld' => $encode($rendered ?? $original), 'jsonld_total' => count($rendered ?? $original), 'extracts' => $extracts, 'meta' => ['title' => 'Example']],
            requiredScripts: [['prefix' => self::GTM, 'loaded' => $gtmLoaded, 'status' => $gtmLoaded ? 200 : null]],
            timings: ['navigation_ms' => 300, 'settle_ms' => 1500, 'total_ms' => 1800],
        );
    }

    /**
     * Visible texts for a development page: starting price and address.
     *
     * @return array<string, string>
     */
    public static function visible(string $price, string $address): array
    {
        return ['starting_price' => $price, 'postcode' => $address];
    }

    public static function finding(MonitoredSource $source, string $entity, string $rule): ?WebsiteFinding
    {
        return WebsiteFinding::query()
            ->where('monitored_source_id', $source->id)
            ->where('entity_key', $entity)
            ->where('rule', $rule)
            ->first();
    }
}
