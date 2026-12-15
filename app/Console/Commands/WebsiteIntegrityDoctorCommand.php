<?php

namespace App\Console\Commands;

use App\Core\Services\WebsiteIntegrity\PlaywrightPageRenderer;
use Illuminate\Console\Command;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Checks the browser runtime without visiting any page: Node.js, the inspector, playwright-core
 * and a browser launch with the sandbox left on.
 */
class WebsiteIntegrityDoctorCommand extends Command
{
    protected $signature = 'contextual-console:website-integrity:doctor';

    protected $description = 'Check that the website integrity browser runtime is installed and can start.';

    public function handle(PlaywrightPageRenderer $renderer): int
    {
        $ok = true;
        $this->line('Website integrity monitoring: '.(config('website_integrity.enabled') ? 'switched on' : 'switched off (WEBSITE_INTEGRITY_ENABLED=false)'));

        $node = (string) config('website_integrity.browser.node_binary', 'node');
        $version = $this->capture([$node, '--version']);
        if ($version === null || preg_match('/^v(\d+)\./', $version, $m) !== 1) {
            $this->error('Node.js: not found ('.$node.'). Set WEBSITE_INTEGRITY_NODE_BINARY or install Node.js 20 or later.');

            return self::FAILURE;
        }
        if ((int) $m[1] < 20) {
            $this->error('Node.js: '.$version.' is too old; version 20 or later is required.');
            $ok = false;
        } else {
            $this->info('Node.js: '.$version);
        }

        $script = resource_path('website-integrity/inspector.mjs');
        if (! is_file($script)) {
            $this->error('Inspector script missing: resources/website-integrity/inspector.mjs');

            return self::FAILURE;
        }
        $this->info('Inspector script: present');

        $playwright = $this->capture([$node, '-e', "process.stdout.write(require('playwright-core/package.json').version)"]);
        if ($playwright === null || $playwright === '') {
            $this->error('playwright-core: not installed. Run "npm install --omit=dev" in the application directory.');

            return self::FAILURE;
        }
        $this->info('playwright-core: '.$playwright);

        $probe = $renderer->probe();
        if (! $probe['ok']) {
            $this->error('Browser: '.$probe['message']);
            $this->line('Install the browser with "npx playwright-core install chromium-headless-shell" (and its system libraries), or set WEBSITE_INTEGRITY_BROWSER_PATH.');

            return self::FAILURE;
        }
        $this->info('Browser: '.$probe['browser_version'].' (launched and closed; no page visited)');

        return $ok ? self::SUCCESS : self::FAILURE;
    }

    /**
     * @param  list<string>  $command
     */
    private function capture(array $command): ?string
    {
        try {
            $process = new Process(
                $command,
                base_path(),
                PlaywrightPageRenderer::isolatedEnvironment(PlaywrightPageRenderer::inheritedEnvironment()),
                null,
                20,
            );
            $process->run();

            return $process->isSuccessful() ? trim($process->getOutput()) : null;
        } catch (Throwable) {
            return null;
        }
    }
}
