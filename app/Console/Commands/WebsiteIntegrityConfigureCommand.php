<?php

namespace App\Console\Commands;

use App\Core\Models\MonitoredSource;
use App\Core\Models\WebsiteMonitor;
use App\Core\Services\WebsiteIntegrity\CheckSuiteRegistry;
use Illuminate\Console\Command;
use InvalidArgumentException;

/**
 * Imports and controls a source's website integrity configuration. The configuration is private
 * operator data stored in the database; it is never committed to this repository.
 */
class WebsiteIntegrityConfigureCommand extends Command
{
    protected $signature = 'contextual-console:website-integrity:configure
        {source : Monitored source key}
        {--file= : Path to the JSON configuration to validate and store}
        {--validate-only : Validate the file without storing it}
        {--enable : Include this source in website inspections}
        {--disable : Stop inspecting this source (findings and history are kept)}
        {--mode= : observe (record findings, report to nobody) or report (include in the daily summary)}';

    protected $description = 'Validate, store, enable or disable website integrity monitoring for a source.';

    public function handle(CheckSuiteRegistry $suites): int
    {
        $source = MonitoredSource::query()->where('key', (string) $this->argument('source'))->first();
        if ($source === null) {
            $this->error('No monitored source has that key.');

            return self::FAILURE;
        }

        if ($this->option('enable') && $this->option('disable')) {
            $this->error('Use either --enable or --disable, not both.');

            return self::FAILURE;
        }

        $mode = $this->option('mode');
        if ($mode !== null && ! in_array($mode, WebsiteMonitor::MODES, true)) {
            $this->error('--mode must be one of: '.implode(', ', WebsiteMonitor::MODES).'.');

            return self::FAILURE;
        }

        $monitor = WebsiteMonitor::query()->where('monitored_source_id', $source->id)->first();

        $file = $this->option('file');
        if (is_string($file) && $file !== '') {
            $config = $this->readConfig($file);
            if ($config === null) {
                return self::FAILURE;
            }

            try {
                $errors = $suites->forConfig($config)->validate($config);
            } catch (InvalidArgumentException $e) {
                $errors = [$e->getMessage()];
            }

            if ($errors !== []) {
                $this->error('The configuration is not valid:');
                foreach ($errors as $error) {
                    $this->line('- '.$error);
                }

                return self::FAILURE;
            }

            $this->info(sprintf('Configuration is valid (%d page(s)).', count((array) ($config['developments'] ?? []))));

            if ($this->option('validate-only')) {
                return self::SUCCESS;
            }

            $hash = hash('sha256', (string) json_encode($config, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
            $monitor ??= new WebsiteMonitor([
                'monitored_source_id' => $source->id,
                'enabled' => false,
                'mode' => WebsiteMonitor::MODE_OBSERVE,
            ]);
            $monitor->config = $config;
            $monitor->config_hash = $hash;
            $monitor->save();
            $this->line('Configuration stored (sha256 '.substr($hash, 0, 12).').');
        } elseif ($this->option('validate-only')) {
            $this->error('--validate-only needs --file.');

            return self::FAILURE;
        }

        if ($monitor === null) {
            $this->error('This source has no website integrity configuration yet. Import one with --file.');

            return self::FAILURE;
        }

        if ($this->option('enable')) {
            $monitor->enabled = true;
        }
        if ($this->option('disable')) {
            $monitor->enabled = false;
        }
        if (is_string($mode)) {
            $monitor->mode = $mode;
        }
        $monitor->save();

        $this->line(sprintf(
            'source=%s enabled=%s mode=%s pages=%d',
            (string) $source->key,
            $monitor->enabled ? 'yes' : 'no',
            $monitor->mode,
            count((array) (($monitor->config ?? [])['developments'] ?? [])),
        ));

        if (! config('website_integrity.enabled')) {
            $this->warn('Website integrity monitoring is switched off for this installation (WEBSITE_INTEGRITY_ENABLED). Nothing will run until it is switched on.');
        }

        return self::SUCCESS;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function readConfig(string $file): ?array
    {
        if (! is_file($file) || ! is_readable($file)) {
            $this->error('The configuration file cannot be read.');

            return null;
        }

        if (filesize($file) > 1_000_000) {
            $this->error('The configuration file is larger than 1 MB.');

            return null;
        }

        $decoded = json_decode((string) file_get_contents($file), true);
        if (! is_array($decoded)) {
            $this->error('The configuration file is not valid JSON: '.json_last_error_msg());

            return null;
        }

        return $decoded;
    }
}
