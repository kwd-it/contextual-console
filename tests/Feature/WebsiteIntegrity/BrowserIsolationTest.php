<?php

use App\Core\Services\WebsiteIntegrity\PlaywrightPageRenderer;
use App\Core\Services\WebsiteIntegrity\RenderJob;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/*
 * The browser runs untrusted page scripts, so its process must not inherit the Console's
 * credentials, and its network access is limited to the configured hosts.
 */

it('removes every inherited variable except operating system basics', function () {
    $env = PlaywrightPageRenderer::isolatedEnvironment([
        'PATH' => '/usr/bin',
        'Path' => 'C:\\Windows',
        'HOME' => '/home/console',
        'APP_KEY' => 'base64:secret',
        'DB_PASSWORD' => 'secret',
        'MAIL_PASSWORD' => 'secret',
        'PLOTS_FEED_TOKEN' => 'secret',
        'AWS_SECRET_ACCESS_KEY' => 'secret',
        'NODE_OPTIONS' => '--require /tmp/x.js',
        'HTTPS_PROXY' => 'http://proxy.internal:3128',
    ], '/opt/ms-playwright');

    expect($env['PATH'])->toBe('/usr/bin')
        ->and($env['Path'])->toBe('C:\\Windows')
        ->and($env['HOME'])->toBe('/home/console')
        ->and($env['APP_KEY'])->toBeFalse()
        ->and($env['DB_PASSWORD'])->toBeFalse()
        ->and($env['MAIL_PASSWORD'])->toBeFalse()
        ->and($env['PLOTS_FEED_TOKEN'])->toBeFalse()
        ->and($env['AWS_SECRET_ACCESS_KEY'])->toBeFalse()
        ->and($env['NODE_OPTIONS'])->toBeFalse()
        ->and($env['HTTPS_PROXY'])->toBeFalse()
        ->and($env['PLAYWRIGHT_BROWSERS_PATH'])->toBe('/opt/ms-playwright');
});

it('starts Node without the Console secrets in its environment', function () {
    $node = (new ExecutableFinder)->find('node');
    if ($node === null) {
        $this->markTestSkipped('Node.js is not installed.');
    }

    $_ENV['WI_TEST_FEED_TOKEN'] = 'never-in-the-browser';
    putenv('WI_TEST_FEED_TOKEN=never-in-the-browser');

    try {
        $process = new Process(
            [$node, '-e', 'process.stdout.write(JSON.stringify(process.env))'],
            null,
            PlaywrightPageRenderer::isolatedEnvironment(PlaywrightPageRenderer::inheritedEnvironment()),
        );
        $process->mustRun();
        $seen = json_decode($process->getOutput(), true);
    } finally {
        unset($_ENV['WI_TEST_FEED_TOKEN']);
        putenv('WI_TEST_FEED_TOKEN');
    }

    $names = array_map('strtoupper', array_keys($seen));
    expect($names)->not->toContain('WI_TEST_FEED_TOKEN')
        ->and($names)->not->toContain('APP_KEY')
        ->and($names)->not->toContain('DB_DATABASE')
        ->and(json_encode($seen))->not->toContain('never-in-the-browser');
});

it('sends the browser a job that blocks private networks and tracking by default', function () {
    $renderer = new PlaywrightPageRenderer;
    $payload = (fn () => $this->payload(new RenderJob(
        pages: [['key' => 'a', 'url' => 'https://homes.example.test/a/', 'selectors' => []]],
        allowedHosts: ['homes.example.test'],
        blockedUrlPatterns: ['/custom-beacon'],
    ), (array) config('website_integrity.browser')))->call($renderer);

    expect($payload['allow_private_network'])->toBeFalse()
        ->and($payload['allowed_hosts'])->toBe(['homes.example.test'])
        ->and($payload['blocked_url_patterns'])->toContain('/g/collect', '/wp-admin/admin-ajax.php', '/custom-beacon')
        ->and($payload['user_agent'])->toContain('ContextualConsoleIntegrityMonitor');
});

it('keeps the Chromium sandbox on', function () {
    $script = (string) file_get_contents(resource_path('website-integrity/inspector.mjs'));

    expect($script)->toContain('chromiumSandbox: true')
        ->and($script)->not->toContain('chromiumSandbox: false')
        ->and($script)->not->toContain('--no-sandbox')
        ->and($script)->not->toContain('--disable-web-security')
        ->and($script)->toContain('ignoreHTTPSErrors: false')
        ->and($script)->toContain("serviceWorkers: 'block'");
});

it('treats a browser process that did not finish cleanly as a batch error, keeping its pages', function (string $key, string $error) {
    if ((new ExecutableFinder)->find('node') === null) {
        $this->markTestSkipped('Node.js is not installed.');
    }

    $batch = (new PlaywrightPageRenderer(base_path('tests/Fixtures/website-integrity/crashing-inspector.mjs')))->render(new RenderJob(
        pages: [['key' => $key, 'url' => 'https://homes.example.test/a/', 'selectors' => []]],
        allowedHosts: ['homes.example.test'],
    ));

    expect($batch->error)->toContain($error)
        ->and($batch->page($key)->ok)->toBeTrue();
})->with([
    'non-zero exit after page output' => ['meadow-crash', 'exited with code 3'],
    'clean exit without finishing' => ['meadow-view', 'ended before finishing'],
]);

/*
 * Real browser run against the synthetic fixture site. Opt in with WEBSITE_INTEGRITY_BROWSER_TESTS=1
 * after "npm install" and "npx playwright-core install chromium-headless-shell".
 */
it('renders the fixture site in a real browser and refuses requests outside the allowlist', function () {
    if (getenv('WEBSITE_INTEGRITY_BROWSER_TESTS') !== '1') {
        $this->markTestSkipped('Set WEBSITE_INTEGRITY_BROWSER_TESTS=1 to run the real browser test.');
    }

    $port = 8800 + random_int(0, 150);
    $log = tempnam(sys_get_temp_dir(), 'wi-log');
    $server = new Process([PHP_BINARY, '-S', '127.0.0.1:'.$port, base_path('tests/Fixtures/website-integrity/site/router.php')], null, ['FIXTURE_REQUEST_LOG' => $log]);
    $server->start();
    usleep(700_000);

    config()->set('website_integrity.browser.allow_private_network', true);
    config()->set('website_integrity.browser.page_delay_ms', 100);
    config()->set('website_integrity.browser.settle_timeout_seconds', 4);

    $base = 'http://127.0.0.1:'.$port;
    try {
        $batch = (new PlaywrightPageRenderer)->render(new RenderJob(
            pages: [
                ['key' => 'meadow-view', 'url' => $base.'/developments/meadow-view/', 'selectors' => ['starting_price' => '.development-price']],
                ['key' => 'orchard-rise', 'url' => $base.'/developments/orchard-rise/', 'selectors' => []],
                ['key' => 'riverside', 'url' => $base.'/developments/riverside-quarter/', 'selectors' => []],
                ['key' => 'old-mill', 'url' => $base.'/developments/old-mill/', 'selectors' => []],
                ['key' => 'slow-lane', 'url' => $base.'/developments/slow-lane/', 'selectors' => ['starting_price' => '.development-price']],
            ],
            allowedHosts: ['127.0.0.1'],
            allowedScriptHosts: ['localhost'],
            requiredScriptPrefixes: ['http://localhost:'.$port.'/gtm.js'],
        ));
        $requests = (string) file_get_contents($log);
    } finally {
        $server->stop();
        @unlink($log);
    }

    $meadow = $batch->page('meadow-view');
    expect($batch->error)->toBeNull()
        ->and($meadow->ok)->toBeTrue()
        ->and($meadow->originalJsonLd())->toBe([])
        ->and($meadow->renderedJsonLd())->toHaveCount(1)
        ->and($meadow->renderComplete())->toBeTrue()
        ->and($meadow->renderedExtract('starting_price')['matches'][0]['text'])->toContain('410,000')
        ->and($batch->page('orchard-rise')->renderedJsonLd()[0]['text'])->toContain('400000')
        ->and($batch->page('riverside')->finalUrl)->toEndWith('/developments/riverside-quarter-phase-2/')
        ->and($batch->page('riverside')->blocked['by_reason'])->toHaveKey('redirect_host')
        ->and($batch->page('old-mill')->ok)->toBeFalse()
        ->and($batch->page('old-mill')->failureType)->toBe('redirect_blocked')
        ->and($batch->page('slow-lane')->settled)->toBeFalse()
        // Analytics beacons, tracking pixels and form posts never reached any server.
        ->and($requests)->not->toContain('/g/collect')
        ->and($requests)->not->toContain('POST')
        ->and($requests)->not->toContain('127.0.0.2');
})->group('browser');
