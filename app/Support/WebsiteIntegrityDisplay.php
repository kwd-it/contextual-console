<?php

namespace App\Support;

use App\Core\Models\WebsiteFinding;
use App\Core\Models\WebsiteInspectionRun;
use App\Domains\Housebuilder\WebsiteIntegrity\HousebuilderDevelopmentCheckSuite as Checks;

/**
 * Plain-language labels for website integrity pages.
 */
final class WebsiteIntegrityDisplay
{
    public static function rule(?string $rule): string
    {
        return match ($rule) {
            Checks::RULE_STRUCTURED_SYNTAX => 'Structured data syntax',
            Checks::RULE_STRUCTURED_ENTITY => 'Structured data for the development',
            Checks::RULE_PRICE_STRUCTURED => 'Starting price in structured data',
            Checks::RULE_PRICE_VISIBLE => 'Starting price on the page',
            Checks::RULE_POSTCODE_STRUCTURED => 'Postcode in structured data',
            Checks::RULE_POSTCODE_VISIBLE => 'Postcode on the page',
            default => ucfirst(str_replace('_', ' ', (string) $rule)),
        };
    }

    public static function origin(?string $origin): string
    {
        if ($origin === null || $origin === '') {
            return '-';
        }

        if (str_starts_with($origin, 'structured_data:')) {
            $parts = array_map(fn (string $o) => match ($o) {
                'server' => 'in the server HTML',
                'injected' => 'added by a script',
                'modified' => 'changed by a script',
                default => $o,
            }, explode(',', substr($origin, strlen('structured_data:'))));

            return 'Structured data ('.implode(', ', $parts).')';
        }

        return match ($origin) {
            Checks::ORIGIN_VISIBLE => 'Visible on the rendered page',
            Checks::ORIGIN_PLOT_DATA => 'WordPress plot data (lowest available plot price)',
            Checks::ORIGIN_CONFIGURATION => 'Monitor configuration',
            Checks::ORIGIN_LIFECYCLE => 'Development lifecycle in the monitor configuration',
            default => $origin,
        };
    }

    public static function blockOrigin(?string $origin): string
    {
        return match ($origin) {
            'server' => 'Server HTML',
            'injected' => 'Added by script',
            'modified' => 'Changed by script',
            default => (string) $origin,
        };
    }

    public static function reason(?string $reason): string
    {
        return match ($reason) {
            null, '' => '-',
            'page_failed' => 'The page could not be inspected',
            'render_incomplete' => 'The page kept changing until the settle timeout',
            'required_script_missing' => 'A required script (for example the tag manager) did not load',
            'evidence_truncated' => 'Structured data exceeded the evidence size limits',
            'value_truncated' => 'More matching elements or text than the evidence limits keep, so the value was not compared',
            'batch_incomplete' => 'The browser batch ended in an error, so a passing result was not used to verify a recovery',
            'selector_not_found' => 'The configured element was not found or not visible',
            'selector_not_configured' => 'No selector is configured for this value',
            'selector_invalid' => 'The configured selector is not valid CSS',
            'value_ambiguous' => 'Several different values were found',
            'value_unparseable' => 'No value could be read from the element',
            'entity_missing' => 'No structured data entity for the development',
            'no_reference' => 'Nothing to compare against',
            'not_applicable' => 'Not applicable',
            'recent_feed_change' => 'A plot changed recently; the page may not have caught up yet',
            'feed_unavailable' => 'No plot snapshot is available',
            'feed_stale' => 'The latest plot snapshot is too old',
            'feed_ingest_failed' => 'The latest plot ingest failed',
            'feed_truncated' => 'The plot snapshot may have been cut short by pagination limits',
            'feed_mapping_missing' => 'No plot data mapping is configured for the development',
            'feed_mapping_empty' => 'No plots in the snapshot match the development mapping',
            'feed_duplicate_ids' => 'Plot data contains conflicting duplicate IDs',
            'feed_prices_missing' => 'Some available plots have no price in WordPress plot data',
            'feed_status_unrecognised' => 'Plot data contains a status the monitor does not recognise',
            'page_not_configured' => 'The page is no longer in the monitor configuration',
            'check_not_configured' => 'The check no longer applies to this page',
            'evaluation_error' => 'The page evidence could not be evaluated',
            default => ucfirst(str_replace('_', ' ', $reason)),
        };
    }

    public static function stateBadge(?string $state): string
    {
        return match ($state) {
            WebsiteFinding::STATE_ACTIVE => 'cc-badge--fail',
            WebsiteFinding::STATE_UNVERIFIED, WebsiteFinding::STATE_RECOVERING => 'cc-badge--warn',
            WebsiteFinding::STATE_RESOLVED => 'cc-badge--ok',
            default => 'cc-badge--neutral',
        };
    }

    public static function runBadge(?string $status): string
    {
        return match ($status) {
            WebsiteInspectionRun::STATUS_COMPLETED => 'cc-badge--ok',
            WebsiteInspectionRun::STATUS_PARTIAL, WebsiteInspectionRun::STATUS_RUNNING => 'cc-badge--warn',
            WebsiteInspectionRun::STATUS_FAILED => 'cc-badge--fail',
            default => 'cc-badge--neutral',
        };
    }

    public static function feed(?string $status): string
    {
        return match ($status) {
            WebsiteInspectionRun::FEED_FRESH => 'Recent and complete',
            WebsiteInspectionRun::FEED_STALE => 'Out of date',
            WebsiteInspectionRun::FEED_TRUNCATED => 'Possibly incomplete',
            WebsiteInspectionRun::FEED_UNAVAILABLE => 'Unavailable',
            WebsiteInspectionRun::FEED_NOT_USED => 'Not used',
            default => '-',
        };
    }

    public static function transition(?string $transition): string
    {
        return match ($transition) {
            null, '' => '-',
            'detected' => 'Detected (awaiting verification)',
            'confirmed' => 'Confirmed',
            'not_confirmed' => 'Not confirmed on re-check',
            'recovering' => 'Passed (recovery not yet verified)',
            'resolved' => 'Recovery verified',
            'relapsed' => 'Failing again',
            'reappeared' => 'Seen again after recovery',
            'recurred' => 'Recurrence confirmed',
            'changed' => 'Materially changed',
            'retired' => 'No longer monitored',
            default => ucfirst(str_replace('_', ' ', $transition)),
        };
    }
}
