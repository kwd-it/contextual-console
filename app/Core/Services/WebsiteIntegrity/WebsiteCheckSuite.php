<?php

namespace App\Core\Services\WebsiteIntegrity;

use App\Core\Models\WebsiteMonitor;
use Carbon\CarbonInterface;

/**
 * A domain-specific set of website checks (for example housebuilder development pages). The core
 * service handles rendering, evidence, findings and reporting; a suite decides which pages to
 * render and what the captured evidence means.
 */
interface WebsiteCheckSuite
{
    /**
     * Validate a monitor configuration; an empty list means valid.
     *
     * @param  array<string, mixed>  $config
     * @return list<string>
     */
    public function validate(array $config): array;

    public function renderJob(WebsiteMonitor $monitor): RenderJob;

    /**
     * Gather independent evidence once per run (for example the latest plot snapshot).
     */
    public function prepare(WebsiteMonitor $monitor, CarbonInterface $now): SuitePreparation;

    /**
     * @return list<CheckResult>
     */
    public function evaluate(WebsiteMonitor $monitor, RenderedPage $page, SuitePreparation $preparation, CarbonInterface $now): array;

    /**
     * Entity keys the configuration currently monitors.
     *
     * @return list<string>
     */
    public function entityKeys(WebsiteMonitor $monitor): array;

    /**
     * Intentional differences the operator recorded, with a reason.
     *
     * @return list<array{entity: string, rule: string, reason: string, observed: string|null, until: string|null}>
     */
    public function exceptions(WebsiteMonitor $monitor): array;

    /**
     * Seconds to wait before rendering pages again to verify a change.
     */
    public function recheckDelaySeconds(WebsiteMonitor $monitor): int;

    /**
     * Human label for a page key, used in coverage reporting.
     */
    public function pageLabel(WebsiteMonitor $monitor, string $pageKey): string;
}
