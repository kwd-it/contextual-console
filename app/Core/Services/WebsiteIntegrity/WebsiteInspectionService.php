<?php

namespace App\Core\Services\WebsiteIntegrity;

use App\Core\Models\WebsiteFinding;
use App\Core\Models\WebsiteInspectionRun;
use App\Core\Models\WebsiteMonitor;
use App\Core\Models\WebsitePageCapture;
use Illuminate\Support\Carbon;
use Illuminate\Support\Sleep;
use Throwable;

/**
 * Runs one website inspection for one monitor: renders the configured pages, stores proportionate
 * evidence, evaluates the domain checks, re-checks pages whose result would confirm a finding or
 * verify a recovery, and records run-level coverage. Failures are isolated to the page or run they
 * affect and never resolve findings.
 */
final class WebsiteInspectionService
{
    /** One inspection at a time across the application: a single headless browser. */
    public const LOCK_KEY = 'website-integrity:inspection';

    public const TRIGGER_SCHEDULED = 'scheduled';

    public const TRIGGER_MANUAL = 'manual';

    /** Inconclusive reasons reported as coverage gaps, grouped for reporting. */
    public const COVERAGE_GROUPS = [
        'page_failed' => 'pages_failed',
        'render_incomplete' => 'evidence_incomplete',
        'required_script_missing' => 'evidence_incomplete',
        'evidence_truncated' => 'evidence_incomplete',
        'selector_not_found' => 'values_unreadable',
        'selector_invalid' => 'values_unreadable',
        'value_ambiguous' => 'values_unreadable',
        'value_unparseable' => 'values_unreadable',
        'value_truncated' => 'values_unreadable',
        'feed_unavailable' => 'plot_comparison_unavailable',
        'feed_stale' => 'plot_comparison_unavailable',
        'feed_ingest_failed' => 'plot_comparison_unavailable',
        'feed_truncated' => 'plot_comparison_unavailable',
        'feed_mapping_missing' => 'plot_comparison_unavailable',
        'feed_mapping_empty' => 'plot_comparison_unavailable',
        'feed_duplicate_ids' => 'plot_comparison_unavailable',
        'feed_prices_missing' => 'plot_comparison_unavailable',
        'feed_status_unrecognised' => 'plot_comparison_unavailable',
        'recent_feed_change' => 'publishing_delay',
        'batch_incomplete' => 'inspection_incomplete',
    ];

    public function __construct(
        private PageRenderer $renderer,
        private CheckSuiteRegistry $suites,
        private FindingLifecycleService $lifecycle,
    ) {}

    /**
     * Mark runs left "running" by a stopped process as failed, so coverage never reads them as
     * in progress forever.
     */
    public function abandonStaleRuns(): int
    {
        return WebsiteInspectionRun::query()
            ->where('status', WebsiteInspectionRun::STATUS_RUNNING)
            ->where('started_at', '<', now()->subMinutes(WebsiteInspectionRun::ABANDONED_AFTER_MINUTES))
            ->update([
                'status' => WebsiteInspectionRun::STATUS_FAILED,
                'finished_at' => now(),
                'error_message' => 'The inspection did not finish (the process stopped).',
            ]);
    }

    /**
     * @param  array{trigger?: string, recheck?: bool, pages?: list<string>|null}  $options
     */
    public function inspect(WebsiteMonitor $monitor, array $options = []): WebsiteInspectionRun
    {
        $startedAt = now();
        $trigger = $options['trigger'] ?? self::TRIGGER_MANUAL;
        $recheck = $options['recheck'] ?? true;
        $onlyPages = $options['pages'] ?? null;

        $targeted = is_array($onlyPages) && $onlyPages !== [];

        $run = WebsiteInspectionRun::create([
            'monitored_source_id' => $monitor->monitored_source_id,
            'trigger' => $trigger,
            'scope' => $targeted ? WebsiteInspectionRun::SCOPE_TARGETED : WebsiteInspectionRun::SCOPE_FULL,
            'mode' => $monitor->mode,
            'status' => WebsiteInspectionRun::STATUS_RUNNING,
            'started_at' => $startedAt,
            'config_hash' => $monitor->config_hash,
        ]);

        try {
            $config = (array) $monitor->config;
            $suite = $this->suites->forConfig($config);

            $errors = $suite->validate($config);
            if ($errors !== []) {
                return $this->fail($run, 'The monitor configuration is invalid: '.implode(' ', array_slice($errors, 0, 3)));
            }

            $preparation = $suite->prepare($monitor, $startedAt);
            $job = $suite->renderJob($monitor);
            $configuredPages = count($job->pages);
            if ($targeted) {
                $job = $job->onlyPages($onlyPages);
            }

            $run->update([
                // A page list that happens to name every configured page is full coverage.
                'scope' => $targeted && count($job->pages) < $configuredPages
                    ? WebsiteInspectionRun::SCOPE_TARGETED
                    : WebsiteInspectionRun::SCOPE_FULL,
                'pages_planned' => count($job->pages),
                'plot_snapshot_id' => $preparation->plotSnapshotId,
                'feed_status' => $preparation->feedStatus,
            ]);

            if ($job->pages === []) {
                return $this->fail($run, 'No configured page matched the requested page keys.');
            }

            $exceptions = $suite->exceptions($monitor);
            $batch = $this->renderer->render($job);
            $browserVersion = $batch->browserVersion;
            $renderMs = $batch->durationMs;

            /** @var array<string, array{page: RenderedPage, results: list<CheckResult>, attempts: int, verification_incomplete: bool}> $final */
            $final = [];
            foreach ($job->pages as $spec) {
                $page = $batch->page($spec['key'])
                    ?? RenderedPage::failed($spec['key'], $spec['url'], 'no_result', $batch->error ?? 'The browser returned no result for this page.');
                $final[$spec['key']] = [
                    'page' => $page,
                    'results' => $this->evaluateAndApply($run, $monitor, $suite, $page, 1, $preparation, $exceptions, $batch->error),
                    'attempts' => 1,
                    'verification_incomplete' => false,
                ];
            }

            $rechecked = [];
            $recheckError = null;
            if ($recheck) {
                $rechecked = $this->pagesToRecheck($run, $final);
                if ($rechecked !== []) {
                    Sleep::for($suite->recheckDelaySeconds($monitor))->seconds();
                    $second = $this->renderer->render($job->onlyPages($rechecked));
                    $recheckError = $second->error;
                    $browserVersion ??= $second->browserVersion;
                    $renderMs += $second->durationMs;

                    foreach ($rechecked as $key) {
                        $spec = collect($job->pages)->firstWhere('key', $key);
                        $page = $second->page($key)
                            ?? RenderedPage::failed($key, (string) ($spec['url'] ?? ''), 'no_result', $second->error ?? 'The browser returned no result for this page.');
                        $results = $this->evaluateAndApply($run, $monitor, $suite, $page, 2, $preparation, $exceptions, $second->error);

                        if ($page->ok && $second->error === null) {
                            $final[$key] = ['page' => $page, 'results' => $results, 'attempts' => 2, 'verification_incomplete' => false];
                        } else {
                            $final[$key]['attempts'] = 2;
                            $final[$key]['verification_incomplete'] = true;
                        }
                    }
                }
            }

            $okPages = array_keys(array_filter($final, fn (array $e) => $e['page']->ok));
            $producedIdentities = [];
            foreach ($final as $entry) {
                foreach ($entry['results'] as $result) {
                    $producedIdentities[] = $result->identity();
                }
            }

            $retired = $this->lifecycle->retireUnconfigured(
                $run,
                $suite->entityKeys($monitor),
                $this->entityKeysFor($final, $okPages),
                array_values(array_unique($producedIdentities)),
                now(),
            );
            $this->lifecycle->refreshExceptions($monitor->monitored_source_id, $exceptions, now());

            $errors = array_values(array_filter([
                $batch->error,
                $recheckError !== null ? 'Recheck: '.$recheckError : null,
            ], fn (?string $e) => $e !== null && $e !== ''));

            return $this->finish($run, $monitor, $suite, $preparation, $final, $rechecked, $retired, $errors !== [] ? implode(' ', $errors) : null, $browserVersion, $renderMs);
        } catch (Throwable $e) {
            report($e);

            return $this->fail($run, 'The inspection stopped unexpectedly: '.mb_substr($e->getMessage(), 0, 300));
        }
    }

    /**
     * @param  list<array{entity: string, rule: string, reason: string, observed: string|null, until: string|null}>  $exceptions
     * @return list<CheckResult>
     */
    private function evaluateAndApply(
        WebsiteInspectionRun $run,
        WebsiteMonitor $monitor,
        WebsiteCheckSuite $suite,
        RenderedPage $page,
        int $attempt,
        SuitePreparation $preparation,
        array $exceptions,
        ?string $batchError = null,
    ): array {
        $now = now();
        $capture = $this->storeCapture($run, $page, $attempt, $now);

        try {
            $results = $suite->evaluate($monitor, $page, $preparation, $now);
        } catch (Throwable $e) {
            // A malformed page must not stop the other pages.
            report($e);
            $capture->update([
                'outcome' => WebsitePageCapture::OUTCOME_FAILED,
                'failure_type' => 'evaluation_error',
                'failure_message' => mb_substr($e->getMessage(), 0, 300),
            ]);

            return $suite->evaluate($monitor, RenderedPage::failed($page->key, $page->url, 'evaluation_error', 'The page evidence could not be evaluated.'), $preparation, $now);
        }

        // A batch that ended in an error is not trusted to show that a problem has gone: its passes are
        // recorded as inconclusive so they cannot start or complete a recovery. Failures still count.
        if ($batchError !== null) {
            $results = array_map(fn (CheckResult $r) => $r->isPass() ? $r->asInconclusive('batch_incomplete') : $r, $results);
        }

        foreach ($results as $result) {
            $this->lifecycle->apply($run, $result, $capture, $exceptions, $now);
        }

        return $results;
    }

    /**
     * Pages where rendering again would confirm a finding or verify a recovery.
     *
     * @param  array<string, array{page: RenderedPage, results: list<CheckResult>, attempts: int, verification_incomplete: bool}>  $final
     * @return list<string>
     */
    private function pagesToRecheck(WebsiteInspectionRun $run, array $final): array
    {
        $identities = [];
        foreach ($final as $entry) {
            foreach ($entry['results'] as $result) {
                if (! $result->isInconclusive()) {
                    $identities[] = $result->identity();
                }
            }
        }

        if ($identities === []) {
            return [];
        }

        $findings = WebsiteFinding::query()
            ->where('monitored_source_id', $run->monitored_source_id)
            ->whereIn('identity', array_values(array_unique($identities)))
            ->get()
            ->keyBy('identity');

        $keys = [];
        foreach ($final as $key => $entry) {
            foreach ($entry['results'] as $result) {
                $finding = $findings->get($result->identity());
                if ($finding !== null && FindingStateMachine::recheckWouldAdvance(FindingLifecycleService::machineState($finding), $result)) {
                    $keys[] = (string) $key;
                    break;
                }
            }
        }

        return $keys;
    }

    private function storeCapture(WebsiteInspectionRun $run, RenderedPage $page, int $attempt, Carbon $now): WebsitePageCapture
    {
        $maxBlockBytes = (int) config('website_integrity.evidence.max_block_bytes', 65536);
        $document = new StructuredDataDocument($page->originalJsonLd(), $page->renderedJsonLd());

        $blocks = array_map(fn (array $b) => [
            'index' => $b['index'],
            'origin' => $b['origin'],
            'valid' => $b['valid'],
            'error' => $b['error'],
            'bytes' => $b['bytes'],
            'truncated' => $b['truncated'],
            'text' => $b['text'] !== null ? mb_strcut($b['text'], 0, $maxBlockBytes) : null,
        ], $document->blocks());

        $evidence = [
            'jsonld' => $blocks,
            'removed_server_blocks' => $document->removedServerBlockCount(),
            'original' => [
                'sha256' => $page->original['sha256'] ?? null,
                'bytes' => $page->original['bytes'] ?? null,
                'jsonld_count' => count($page->originalJsonLd()),
                'too_large' => ($page->original['too_large'] ?? false) === true,
                'extracts' => self::compactExtracts($page->original['extracts'] ?? []),
            ],
            'rendered' => [
                'sha256' => $page->rendered['sha256'] ?? null,
                'bytes' => $page->rendered['bytes'] ?? null,
                'extracts' => self::compactExtracts($page->rendered['extracts'] ?? []),
                'meta' => is_array($page->rendered['meta'] ?? null) ? $page->rendered['meta'] : null,
            ],
            'redirects' => array_slice($page->redirects, 0, 10),
            'required_scripts' => $page->requiredScripts,
            'blocked' => [
                'count' => (int) ($page->blocked['count'] ?? 0),
                'by_reason' => is_array($page->blocked['by_reason'] ?? null) ? $page->blocked['by_reason'] : [],
                'hosts' => array_slice(is_array($page->blocked['hosts'] ?? null) ? $page->blocked['hosts'] : [], 0, 20),
            ],
            'timings' => $page->timings,
            'console_errors' => $page->consoleErrors,
            'incomplete_reason' => $page->incompleteReason(),
        ];

        return WebsitePageCapture::create([
            'website_inspection_run_id' => $run->id,
            'monitored_source_id' => $run->monitored_source_id,
            'page_key' => $page->key,
            'attempt' => $attempt,
            'url' => mb_substr($page->url, 0, 2000),
            'final_url' => $page->finalUrl !== null ? mb_substr($page->finalUrl, 0, 2000) : null,
            'outcome' => $page->ok ? WebsitePageCapture::OUTCOME_OK : WebsitePageCapture::OUTCOME_FAILED,
            'failure_type' => $page->failureType,
            'failure_message' => $page->failureMessage !== null ? mb_substr($page->failureMessage, 0, 500) : null,
            'http_status' => $page->status,
            'settled' => $page->settled,
            'jsonld_server_count' => $document->countByOrigin(StructuredDataDocument::ORIGIN_SERVER),
            'jsonld_rendered_count' => count($document->blocks()),
            'jsonld_injected_count' => $document->countByOrigin(StructuredDataDocument::ORIGIN_INJECTED),
            'jsonld_modified_count' => $document->countByOrigin(StructuredDataDocument::ORIGIN_MODIFIED),
            'jsonld_invalid_count' => $document->invalidBlockCount(),
            'evidence' => $evidence,
            'captured_at' => $now,
        ]);
    }

    /**
     * @param  array<string, array{page: RenderedPage, results: list<CheckResult>, attempts: int, verification_incomplete: bool}>  $final
     * @param  list<string>  $rechecked
     */
    private function finish(
        WebsiteInspectionRun $run,
        WebsiteMonitor $monitor,
        WebsiteCheckSuite $suite,
        SuitePreparation $preparation,
        array $final,
        array $rechecked,
        int $retired,
        ?string $batchError,
        ?string $browserVersion,
        int $renderMs,
    ): WebsiteInspectionRun {
        $passed = 0;
        $failed = 0;
        $inconclusive = 0;
        $reasons = [];
        $coverage = [];
        $pages = [];

        foreach ($final as $key => $entry) {
            $page = $entry['page'];
            foreach ($entry['results'] as $result) {
                match ($result->outcome) {
                    CheckResult::OUTCOME_PASS => $passed++,
                    CheckResult::OUTCOME_FAIL => $failed++,
                    default => $inconclusive++,
                };

                if ($result->isInconclusive() && $result->reason !== null) {
                    $reasons[$result->reason] = ($reasons[$result->reason] ?? 0) + 1;
                    $group = self::COVERAGE_GROUPS[$result->reason] ?? null;
                    if ($group !== null) {
                        $coverage[$group][$result->entityKey] = true;
                    }
                }
            }

            if ($entry['verification_incomplete']) {
                foreach ($entry['results'] as $result) {
                    $coverage['inspection_incomplete'][$result->entityKey] = true;
                }
            }

            $pages[] = [
                'key' => (string) $key,
                'label' => $suite->pageLabel($monitor, (string) $key),
                'url' => $page->url,
                'final_url' => $page->finalUrl,
                'outcome' => $page->ok ? 'ok' : 'failed',
                'failure_type' => $page->failureType,
                'failure_message' => $page->failureMessage !== null ? mb_substr($page->failureMessage, 0, 300) : null,
                'settled' => $page->settled,
                'incomplete_reason' => $page->incompleteReason(),
                'attempts' => $entry['attempts'],
                'verification_incomplete' => $entry['verification_incomplete'],
                'checks' => [
                    'passed' => count(array_filter($entry['results'], fn (CheckResult $r) => $r->isPass())),
                    'failed' => count(array_filter($entry['results'], fn (CheckResult $r) => $r->isFail())),
                    'inconclusive' => count(array_filter($entry['results'], fn (CheckResult $r) => $r->isInconclusive())),
                ],
            ];
        }

        $pagesFailed = count(array_filter($final, fn (array $e) => ! $e['page']->ok));
        $pagesInspected = count($final) - $pagesFailed;

        $status = match (true) {
            $pagesInspected === 0 => WebsiteInspectionRun::STATUS_FAILED,
            $pagesFailed > 0 || $batchError !== null => WebsiteInspectionRun::STATUS_PARTIAL,
            default => WebsiteInspectionRun::STATUS_COMPLETED,
        };

        $run->update([
            'status' => $status,
            'finished_at' => now(),
            'pages_inspected' => $pagesInspected,
            'pages_failed' => $pagesFailed,
            'checks_passed' => $passed,
            'checks_failed' => $failed,
            'checks_inconclusive' => $inconclusive,
            'error_message' => $status === WebsiteInspectionRun::STATUS_FAILED
                ? mb_substr($batchError ?? 'No page could be inspected.', 0, 500)
                : ($batchError !== null ? mb_substr($batchError, 0, 500) : null),
            'summary' => [
                'pages' => $pages,
                'inconclusive_reasons' => $reasons,
                'coverage' => array_map(fn (array $entities) => count($entities), $coverage),
                'coverage_entities' => array_map(fn (array $entities) => array_keys($entities), $coverage),
                'feed' => [
                    'status' => $preparation->feedStatus,
                    'snapshot_id' => $preparation->plotSnapshotId,
                ] + $preparation->notes,
                'rechecked_pages' => $rechecked,
                'retired_findings' => $retired,
                'browser_version' => $browserVersion,
                'render_ms' => $renderMs,
            ],
        ]);

        return $run->refresh();
    }

    private function fail(WebsiteInspectionRun $run, string $message): WebsiteInspectionRun
    {
        $run->update([
            'status' => WebsiteInspectionRun::STATUS_FAILED,
            'finished_at' => now(),
            'error_message' => mb_substr($message, 0, 500),
        ]);

        return $run->refresh();
    }

    /**
     * @param  array<string, array{page: RenderedPage, results: list<CheckResult>}>  $final
     * @param  list<string>  $okPages
     * @return list<string>
     */
    private function entityKeysFor(array $final, array $okPages): array
    {
        $keys = [];
        foreach ($okPages as $pageKey) {
            foreach ($final[$pageKey]['results'] ?? [] as $result) {
                $keys[$result->entityKey] = true;
            }
        }

        return array_keys($keys);
    }

    /**
     * @return array<string, mixed>
     */
    private static function compactExtracts(mixed $extracts): array
    {
        if (! is_array($extracts)) {
            return [];
        }

        $out = [];
        foreach ($extracts as $name => $extract) {
            if (! is_array($extract)) {
                continue;
            }
            $out[(string) $name] = [
                'selector' => $extract['selector'] ?? null,
                'total' => (int) ($extract['total'] ?? 0),
                'invalid' => ($extract['invalid'] ?? false) === true,
                'matches' => array_map(fn ($m) => [
                    'text' => is_array($m) ? mb_substr((string) ($m['text'] ?? ''), 0, 300) : '',
                    'visible' => is_array($m) ? ($m['visible'] ?? null) : null,
                ], array_slice((array) ($extract['matches'] ?? []), 0, 10)),
            ];
        }

        return $out;
    }
}
