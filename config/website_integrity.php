<?php

/*
 * Website integrity monitoring: global runtime settings. Per-site configuration (pages, entity
 * mappings, expected values, exceptions) is private operator data stored per monitored source with
 * `contextual-console:website-integrity:configure`; see docs/WEBSITE-INTEGRITY.md.
 *
 * The feature is disabled by default. When disabled, nothing is scheduled or inspected and the
 * daily digest is unchanged.
 */
return [
    'enabled' => (bool) env('WEBSITE_INTEGRITY_ENABLED', false),

    // Scheduler time (APP_SCHEDULE_TIMEZONE) for the daily inspection: after the 06:00 plot ingest,
    // before the 06:30 daily digest.
    'schedule_at' => env('WEBSITE_INTEGRITY_SCHEDULE_AT', '06:10'),

    'browser' => [
        // Node.js binary used to run resources/website-integrity/inspector.mjs.
        'node_binary' => env('WEBSITE_INTEGRITY_NODE_BINARY', 'node'),

        // Optional Chromium executable. Empty uses the Playwright-managed headless shell.
        'executable_path' => env('WEBSITE_INTEGRITY_BROWSER_PATH'),

        // Optional directory holding Playwright-managed browsers (PLAYWRIGHT_BROWSERS_PATH).
        'browsers_path' => env('WEBSITE_INTEGRITY_BROWSERS_PATH'),

        'navigation_timeout_seconds' => (int) env('WEBSITE_INTEGRITY_NAVIGATION_TIMEOUT', 30),
        'settle_timeout_seconds' => (int) env('WEBSITE_INTEGRITY_SETTLE_TIMEOUT', 10),
        'stable_window_ms' => 1500,
        'page_delay_ms' => (int) env('WEBSITE_INTEGRITY_PAGE_DELAY_MS', 1500),

        // Hard ceiling for one browser batch, whatever the page count.
        'max_batch_seconds' => (int) env('WEBSITE_INTEGRITY_MAX_BATCH_SECONDS', 900),

        // Upper limit of pages per source per run.
        'max_pages' => (int) env('WEBSITE_INTEGRITY_MAX_PAGES', 60),

        'user_agent' => env(
            'WEBSITE_INTEGRITY_USER_AGENT',
            'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/160.0 Safari/537.36 ContextualConsoleIntegrityMonitor/1.0',
        ),

        // URL fragments refused even on allowed hosts: analytics, advertising and conversion endpoints.
        'blocked_url_patterns' => [
            '/gtag/js',
            '/g/collect',
            '/j/collect',
            '/collect?',
            'google-analytics.com',
            'analytics.google.com',
            'googleadservices.com',
            'doubleclick.net',
            'facebook.',
            'connect.facebook.net',
            'hotjar.',
            'clarity.ms',
            'linkedin.',
            'bing.com',
            '/wp-admin/admin-ajax.php',
        ],

        // Local fixtures only: allow loopback and private addresses. Never enable in production.
        'allow_private_network' => (bool) env('WEBSITE_INTEGRITY_ALLOW_PRIVATE_NETWORK', false),
    ],

    'evidence' => [
        // Captures and unchanged observations older than this are pruned after scheduled runs.
        // The latest capture referenced by each finding is always kept.
        'retention_days' => (int) env('WEBSITE_INTEGRITY_RETENTION_DAYS', 90),
        'max_block_bytes' => 65536,
        'max_blocks' => 30,
    ],
];
