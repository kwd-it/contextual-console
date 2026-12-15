<?php

/*
 * Router for the synthetic website-integrity fixture site, served with PHP's built-in server:
 *
 *   php -S 127.0.0.1:{port} tests/Fixtures/website-integrity/site/router.php
 *
 * Every host and value here is synthetic. 127.0.0.1 plays the monitored site, "localhost" plays a
 * third-party tag manager host, and 127.0.0.2 plays a host outside the allowlist. Each request is
 * appended to the file named by FIXTURE_REQUEST_LOG so tests can prove which requests reached the
 * server.
 */

$log = getenv('FIXTURE_REQUEST_LOG');
$host = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
$hostName = preg_replace('/:\d+$/', '', $host);
$port = (int) ($_SERVER['SERVER_PORT'] ?? 80);
$method = (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET');
$path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);

if (is_string($log) && $log !== '') {
    file_put_contents($log, sprintf("%s %s %s\n", $method, $hostName, $path), FILE_APPEND | LOCK_EX);
}

$tagOrigin = 'http://localhost:'.$port;
$outsideOrigin = 'http://127.0.0.2:'.$port;

if ($hostName === 'localhost') {
    if ($path === '/gtm.js') {
        header('Content-Type: application/javascript');
        echo str_replace(['__OUTSIDE_ORIGIN__', '__TAG_ORIGIN__'], [$outsideOrigin, $tagOrigin], (string) file_get_contents(__DIR__.'/tag-manager.js'));

        return true;
    }

    http_response_code(404);

    return true;
}

if ($hostName !== '127.0.0.1') {
    header('Content-Type: text/html');
    echo '<!doctype html><title>Outside</title><p>Outside the allowlist.</p>';

    return true;
}

$redirects = [
    '/developments/riverside-quarter/' => ['/developments/riverside-quarter-phase-2/', 301],
    '/developments/old-mill/' => [$outsideOrigin.'/developments/old-mill/', 302],
    '/developments/double-hop/' => ['/developments/hop-two/', 301],
    '/developments/hop-two/' => [$outsideOrigin.'/developments/hop-two/', 302],
    '/assets/moved.js' => ['/assets/real.js', 302],
    '/assets/escape.js' => [$outsideOrigin.'/assets/escape.js', 302],
];

if (isset($redirects[$path])) {
    [$location, $status] = $redirects[$path];
    header('Location: '.$location, true, $status);

    return true;
}

$pages = [
    '/developments/meadow-view/' => 'meadow-view.html',
    '/developments/orchard-rise/' => 'orchard-rise.html',
    '/developments/riverside-quarter-phase-2/' => 'riverside-quarter.html',
    '/developments/slow-lane/' => 'slow-lane.html',
];

if ($path === '/assets/real.js') {
    header('Content-Type: application/javascript');
    echo 'window.fixtureAssetLoaded = true;';

    return true;
}

if ($method !== 'GET' && $method !== 'HEAD') {
    http_response_code(405);

    return true;
}

if (! isset($pages[$path])) {
    http_response_code(404);
    header('Content-Type: text/html');
    echo '<!doctype html><title>Not found</title><p>Not found.</p>';

    return true;
}

header('Content-Type: text/html; charset=utf-8');
echo str_replace('__TAG_ORIGIN__', $tagOrigin, (string) file_get_contents(__DIR__.'/pages/'.$pages[$path]));

return true;
