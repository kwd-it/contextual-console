<?php

namespace App\Core\Services\WebsiteIntegrity;

use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Runs resources/website-integrity/inspector.mjs (Node.js + playwright-core + Chromium) for a batch
 * of pages. The child process receives a scrubbed environment: none of the Console's own variables
 * (application key, database, mail, feed credentials) reach the browser.
 */
final class PlaywrightPageRenderer implements PageRenderer
{
    /**
     * Environment variable names the inspector may inherit, compared case-insensitively.
     *
     * @var list<string>
     */
    private const INHERITED_ENVIRONMENT = [
        'PATH', 'HOME', 'TMPDIR', 'TMP', 'TEMP', 'LANG', 'LC_ALL',
        'SYSTEMROOT', 'WINDIR', 'USERPROFILE', 'LOCALAPPDATA', 'APPDATA', 'PROGRAMDATA',
        'PROGRAMFILES', 'PROGRAMFILES(X86)', 'COMSPEC', 'PATHEXT',
    ];

    /**
     * @param  string|null  $scriptPath  The inspector script; tests replace it with a fake.
     */
    public function __construct(private readonly ?string $scriptPath = null) {}

    public function render(RenderJob $job): RenderBatch
    {
        $started = hrtime(true);
        $config = (array) config('website_integrity.browser', []);

        $payload = $this->payload($job, $config);
        $process = $this->process($payload, $config, count($job->pages));

        $stdout = '';
        $error = null;

        try {
            $process->run(function (string $type, string $buffer) use (&$stdout): void {
                if ($type === Process::OUT) {
                    $stdout .= $buffer;
                }
            });
        } catch (ProcessTimedOutException) {
            $error = sprintf('Browser batch exceeded %d seconds and was stopped.', (int) $process->getTimeout());
        } catch (Throwable $e) {
            $error = 'Browser process could not be started: '.$e->getMessage();
        }

        $pages = [];
        $browserVersion = null;
        $done = false;

        foreach (preg_split('/\R/', $stdout) ?: [] as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }

            $decoded = json_decode($line, true);
            if (! is_array($decoded)) {
                continue;
            }

            match ($decoded['type'] ?? null) {
                'page' => $pages[(string) ($decoded['key'] ?? '')] = RenderedPage::fromInspectorLine($decoded),
                'started' => $browserVersion = is_string($decoded['browser_version'] ?? null) ? $decoded['browser_version'] : null,
                'fatal' => $error ??= trim(sprintf('%s: %s', (string) ($decoded['error'] ?? 'error'), (string) ($decoded['message'] ?? ''))),
                'done' => $done = true,
                default => null,
            };
        }

        // Pages emitted before a crash are kept as evidence, but the batch is still an error: a batch
        // that did not finish cleanly is never trusted to verify a recovery.
        if ($error === null && ! $process->isSuccessful()) {
            $stderr = trim((string) $process->getErrorOutput());
            $error = 'Browser process exited with code '.$process->getExitCode()
                .($stderr !== '' ? ': '.mb_substr(strtok($stderr, "\n") ?: $stderr, 0, 300) : '');
        }
        if ($error === null && ! $done) {
            $error = 'Browser process ended before finishing the batch.';
        }

        foreach ($job->pages as $page) {
            if (! isset($pages[$page['key']])) {
                $pages[$page['key']] = RenderedPage::failed(
                    $page['key'],
                    $page['url'],
                    'no_result',
                    $error ?? 'The browser returned no result for this page.',
                );
            }
        }

        return new RenderBatch(
            pages: $pages,
            error: $error,
            browserVersion: $browserVersion,
            durationMs: (int) ((hrtime(true) - $started) / 1_000_000),
        );
    }

    /**
     * Launch and close the browser without visiting any page. Used by the doctor command.
     *
     * @return array{ok: bool, browser_version: string|null, message: string}
     */
    public function probe(): array
    {
        $config = (array) config('website_integrity.browser', []);
        $process = $this->process(['probe' => true, 'executable_path' => $config['executable_path'] ?? null], $config, 1);

        try {
            $process->run();
        } catch (Throwable $e) {
            return ['ok' => false, 'browser_version' => null, 'message' => $e->getMessage()];
        }

        $version = null;
        $message = trim((string) $process->getErrorOutput());
        foreach (preg_split('/\R/', (string) $process->getOutput()) ?: [] as $line) {
            $decoded = json_decode(trim($line), true);
            if (! is_array($decoded)) {
                continue;
            }
            if (($decoded['type'] ?? null) === 'started') {
                $version = is_string($decoded['browser_version'] ?? null) ? $decoded['browser_version'] : null;
            }
            if (($decoded['type'] ?? null) === 'fatal') {
                $message = (string) ($decoded['message'] ?? $message);
            }
        }

        return [
            'ok' => $process->isSuccessful() && $version !== null,
            'browser_version' => $version,
            'message' => $version !== null ? 'Browser launched and closed.' : ($message !== '' ? $message : 'Browser did not start.'),
        ];
    }

    /**
     * Environment for the inspector: every inherited variable is removed except the operating system
     * basics a browser needs; the Playwright browsers path is added when configured.
     *
     * @param  array<string, mixed>  $inherited
     * @return array<string, string|false>
     */
    public static function isolatedEnvironment(array $inherited, ?string $browsersPath = null): array
    {
        $env = [];

        foreach ($inherited as $name => $value) {
            if (! is_string($name) || $name === '') {
                continue;
            }

            $env[$name] = in_array(strtoupper($name), self::INHERITED_ENVIRONMENT, true) && is_string($value)
                ? $value
                : false;
        }

        $env['NODE_OPTIONS'] = false;
        $env['PLAYWRIGHT_BROWSERS_PATH'] = $browsersPath !== null && trim($browsersPath) !== '' ? $browsersPath : false;

        return $env;
    }

    /**
     * @return array<string, mixed>
     */
    public static function inheritedEnvironment(): array
    {
        $server = array_filter($_SERVER, fn ($value) => is_string($value));

        return array_merge($server, $_ENV, getenv());
    }

    /**
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    private function payload(RenderJob $job, array $config): array
    {
        return [
            'pages' => array_map(fn (array $page) => [
                'key' => $page['key'],
                'url' => $page['url'],
                'selectors' => (object) $page['selectors'],
            ], $job->pages),
            'allowed_hosts' => array_values($job->allowedHosts),
            'allowed_script_hosts' => array_values($job->allowedScriptHosts),
            'required_script_prefixes' => array_values($job->requiredScriptPrefixes),
            'blocked_url_patterns' => array_values(array_unique(array_merge(
                (array) ($config['blocked_url_patterns'] ?? []),
                $job->blockedUrlPatterns,
            ))),
            'allow_private_network' => (bool) ($config['allow_private_network'] ?? false),
            'navigation_timeout_ms' => max(1, (int) ($config['navigation_timeout_seconds'] ?? 30)) * 1000,
            'settle_timeout_ms' => max(1, (int) ($config['settle_timeout_seconds'] ?? 10)) * 1000,
            'stable_window_ms' => max(250, (int) ($config['stable_window_ms'] ?? 1500)),
            'page_delay_ms' => max(0, (int) ($config['page_delay_ms'] ?? 1500)),
            'max_pages' => max(1, (int) ($config['max_pages'] ?? 60)),
            'max_block_bytes' => (int) config('website_integrity.evidence.max_block_bytes', 65536),
            'max_blocks' => (int) config('website_integrity.evidence.max_blocks', 30),
            'user_agent' => (string) ($config['user_agent'] ?? ''),
            'executable_path' => $config['executable_path'] ?? null,
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $config
     */
    private function process(array $payload, array $config, int $pageCount): Process
    {
        $perPage = (int) ($config['navigation_timeout_seconds'] ?? 30)
            + (int) ($config['settle_timeout_seconds'] ?? 10)
            + (int) ceil(((int) ($config['page_delay_ms'] ?? 1500)) / 1000)
            + 5;
        $timeout = min(
            max(60, (int) ($config['max_batch_seconds'] ?? 900)),
            60 + $pageCount * $perPage,
        );

        $process = new Process(
            [(string) ($config['node_binary'] ?? 'node'), $this->scriptPath ?? resource_path('website-integrity/inspector.mjs')],
            base_path(),
            self::isolatedEnvironment(self::inheritedEnvironment(), $config['browsers_path'] ?? null),
            json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            $timeout,
        );

        return $process;
    }
}
