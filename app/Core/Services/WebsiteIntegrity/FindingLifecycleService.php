<?php

namespace App\Core\Services\WebsiteIntegrity;

use App\Core\Models\WebsiteCheckBaseline;
use App\Core\Models\WebsiteFinding;
use App\Core\Models\WebsiteFindingObservation;
use App\Core\Models\WebsiteInspectionRun;
use App\Core\Models\WebsitePageCapture;
use Carbon\CarbonInterface;

/**
 * Persists check results as durable findings: one row per source and identity, updated in place,
 * with an observation per evaluation of an existing finding. Review decisions survive repeated
 * observations and are reopened only when the finding materially changes or recurs.
 */
final class FindingLifecycleService
{
    /**
     * @param  list<array{entity: string, rule: string, reason: string, observed: string|null, until: string|null}>  $exceptions
     */
    public function apply(
        WebsiteInspectionRun $run,
        CheckResult $result,
        ?WebsitePageCapture $capture,
        array $exceptions,
        CarbonInterface $now,
    ): ?WebsiteFinding {
        // Decided per check, not per run: a targeted inspection of one page must not use up the
        // baseline of checks it never evaluated, and inconclusive evidence establishes nothing.
        $firstEvaluation = ! $result->isInconclusive() && $this->establishBaseline($run, $result, $now);

        $finding = WebsiteFinding::query()
            ->where('monitored_source_id', $run->monitored_source_id)
            ->where('identity', $result->identity())
            ->first();

        $current = self::machineState($finding);
        $next = FindingStateMachine::next($current, $result);

        if ($finding === null && $next['state'] === null) {
            return null;
        }

        if ($finding === null) {
            $finding = new WebsiteFinding([
                'monitored_source_id' => $run->monitored_source_id,
                'identity' => $result->identity(),
                'entity_type' => $result->entityType,
                'entity_key' => $result->entityKey,
                'rule' => $result->rule,
                'field' => $result->field,
                'review_status' => WebsiteFinding::REVIEW_OPEN,
                'is_baseline' => $firstEvaluation,
                'first_detected_at' => $now,
                'first_run_id' => $run->id,
                'observation_count' => 0,
                'recurrence_count' => 0,
                'change_count' => 0,
            ]);
        }

        $transition = $next['transition'];
        if ($finding->exists && $transition === FindingStateMachine::TRANSITION_DETECTED) {
            // Detected again after a pass (transient) or after the check was retired: present from
            // the start only if the check has no earlier conclusive evaluation on record.
            $finding->is_baseline = $firstEvaluation;
        }
        $finding->entity_label = $result->entityLabel;
        $finding->last_evaluated_at = $now;
        $finding->last_run_id = $run->id;
        $finding->observation_count = (int) $finding->observation_count + 1;

        if ($result->isFail()) {
            $materialChange = $finding->exists
                && in_array($current['state'], WebsiteFinding::CONFIRMED_STATES, true)
                && $this->differs($finding, $result);

            $finding->kind = (string) $result->kind;
            $finding->severity = (string) $result->severity;
            $finding->message = (string) $result->message;
            $finding->expected_value = self::clip($result->expected);
            $finding->expected_origin = $result->expectedOrigin;
            $finding->observed_value = self::clip($result->observed);
            $finding->observed_origin = $result->observedOrigin;
            $finding->page_url = $result->pageUrl;
            $finding->context = self::context($result);
            $finding->last_detected_at = $now;
            $finding->last_capture_id = $capture?->id ?? $finding->last_capture_id;

            if ($materialChange) {
                $finding->change_count = (int) $finding->change_count + 1;
                $finding->materially_changed_at = $now;
                $transition ??= FindingStateMachine::TRANSITION_CHANGED;
                $this->reopen($finding);
            }

            if ($next['confirmed_now']) {
                $finding->confirmed_at = $now;
                $finding->resolved_at = null;
            }

            if ($next['recurred_now']) {
                $finding->recurrence_count = (int) $finding->recurrence_count + 1;
                $this->reopen($finding);
            }

            [$excepted, $reason] = self::exceptionFor($finding, $exceptions, $now);
            $finding->excepted = $excepted;
            $finding->exception_reason = $reason;
        } elseif ($result->isPass()) {
            $finding->last_capture_id = $capture?->id ?? $finding->last_capture_id;
            if ($next['state'] === WebsiteFinding::STATE_RESOLVED && $current['state'] !== WebsiteFinding::STATE_RESOLVED) {
                $finding->resolved_at = $now;
            }
        }

        if ($next['state'] !== $current['state']) {
            $finding->state_changed_at = $now;
        }

        $finding->state = (string) $next['state'];
        $finding->failure_streak = $next['failure_streak'];
        $finding->pass_streak = $next['pass_streak'];
        $finding->verification = [
            'tokens' => $next['tokens'],
            'recurring' => $next['recurring'],
            'required_distinct_tokens' => $result->isFail() ? $result->requiredDistinctTokens : ($finding->verification['required_distinct_tokens'] ?? 1),
        ];
        $finding->save();

        WebsiteFindingObservation::create([
            'website_finding_id' => $finding->id,
            'website_inspection_run_id' => $run->id,
            'website_page_capture_id' => $capture?->id,
            'outcome' => $result->outcome,
            'kind' => $result->kind,
            'severity' => $result->severity,
            'reason' => $result->reason,
            'expected_value' => self::clip($result->expected),
            'expected_origin' => $result->expectedOrigin,
            'observed_value' => self::clip($result->observed),
            'observed_origin' => $result->observedOrigin,
            'transition' => $transition,
            'observed_at' => $now,
        ]);

        return $finding;
    }

    /**
     * Record the check's first conclusive evaluation. Returns true when this result is that first
     * evaluation.
     */
    private function establishBaseline(WebsiteInspectionRun $run, CheckResult $result, CarbonInterface $now): bool
    {
        $baseline = WebsiteCheckBaseline::query()->firstOrCreate(
            ['monitored_source_id' => $run->monitored_source_id, 'identity' => $result->identity()],
            [
                'entity_key' => $result->entityKey,
                'first_outcome' => $result->outcome,
                'first_run_id' => $run->id,
                'established_at' => $now,
            ],
        );

        return $baseline->wasRecentlyCreated;
    }

    /**
     * @return array{state: string|null, failure_streak: int, pass_streak: int, tokens: list<string>, recurring: bool}
     */
    public static function machineState(?WebsiteFinding $finding): array
    {
        if ($finding === null) {
            return ['state' => null, 'failure_streak' => 0, 'pass_streak' => 0, 'tokens' => [], 'recurring' => false];
        }

        $verification = is_array($finding->verification) ? $finding->verification : [];

        return [
            'state' => $finding->state,
            'failure_streak' => (int) $finding->failure_streak,
            'pass_streak' => (int) $finding->pass_streak,
            'tokens' => array_values(array_filter((array) ($verification['tokens'] ?? []), 'is_string')),
            'recurring' => ($verification['recurring'] ?? false) === true,
        ];
    }

    /**
     * Mark findings that can no longer be evaluated (their page or check is no longer configured).
     *
     * @param  list<string>  $activeIdentities  Identities still produced for the configured pages.
     * @param  list<string>  $configuredEntityKeys
     * @param  list<string>  $evaluatedEntityKeys  Entities whose page was evaluated in this run.
     */
    public function retireUnconfigured(WebsiteInspectionRun $run, array $configuredEntityKeys, array $evaluatedEntityKeys, array $activeIdentities, CarbonInterface $now): int
    {
        $retired = 0;
        $findings = WebsiteFinding::query()
            ->where('monitored_source_id', $run->monitored_source_id)
            ->whereNotIn('state', [WebsiteFinding::STATE_RETIRED, WebsiteFinding::STATE_TRANSIENT, WebsiteFinding::STATE_RESOLVED])
            ->get();

        foreach ($findings as $finding) {
            $unconfigured = ! in_array($finding->entity_key, $configuredEntityKeys, true);
            $notProduced = in_array($finding->entity_key, $evaluatedEntityKeys, true)
                && ! in_array($finding->identity, $activeIdentities, true);

            if (! $unconfigured && ! $notProduced) {
                continue;
            }

            $finding->state = WebsiteFinding::STATE_RETIRED;
            $finding->state_changed_at = $now;
            $finding->failure_streak = 0;
            $finding->pass_streak = 0;
            $finding->verification = ['tokens' => [], 'recurring' => false];
            $finding->save();

            WebsiteFindingObservation::create([
                'website_finding_id' => $finding->id,
                'website_inspection_run_id' => $run->id,
                'outcome' => CheckResult::OUTCOME_INCONCLUSIVE,
                'reason' => $unconfigured ? 'page_not_configured' : 'check_not_configured',
                'transition' => FindingStateMachine::TRANSITION_RETIRED,
                'observed_at' => $now,
            ]);
            $retired++;
        }

        // A check that is no longer configured starts with a fresh baseline if it comes back.
        WebsiteCheckBaseline::query()
            ->where('monitored_source_id', $run->monitored_source_id)
            ->where(fn ($q) => $q->whereNotIn('entity_key', $configuredEntityKeys)
                ->orWhere(fn ($q) => $q->whereIn('entity_key', $evaluatedEntityKeys)->whereNotIn('identity', $activeIdentities)))
            ->delete();

        return $retired;
    }

    /**
     * Re-evaluate configured exceptions for current findings (an exception may have been added,
     * removed or have expired since the finding was last observed).
     *
     * @param  list<array{entity: string, rule: string, reason: string, observed: string|null, until: string|null}>  $exceptions
     */
    public function refreshExceptions(int $sourceId, array $exceptions, CarbonInterface $now): void
    {
        $findings = WebsiteFinding::query()
            ->where('monitored_source_id', $sourceId)
            ->whereIn('state', WebsiteFinding::CURRENT_STATES)
            ->get();

        foreach ($findings as $finding) {
            [$excepted, $reason] = self::exceptionFor($finding, $exceptions, $now);
            if ($finding->excepted !== $excepted || $finding->exception_reason !== $reason) {
                $finding->excepted = $excepted;
                $finding->exception_reason = $reason;
                $finding->save();
            }
        }
    }

    /**
     * @param  list<array{entity: string, rule: string, reason: string, observed: string|null, until: string|null}>  $exceptions
     * @return array{0: bool, 1: string|null}
     */
    public static function exceptionFor(WebsiteFinding $finding, array $exceptions, CarbonInterface $now): array
    {
        foreach ($exceptions as $exception) {
            if ($exception['entity'] !== $finding->entity_key || $exception['rule'] !== $finding->rule) {
                continue;
            }
            if ($exception['until'] !== null && $now->toDateString() > $exception['until']) {
                continue;
            }
            if ($exception['observed'] !== null && self::normalise($exception['observed']) !== self::normalise((string) $finding->observed_value)) {
                continue;
            }

            return [true, $exception['reason']];
        }

        return [false, null];
    }

    private function differs(WebsiteFinding $finding, CheckResult $result): bool
    {
        return $finding->kind !== $result->kind
            || $finding->severity !== $result->severity
            || $finding->expected_value !== self::clip($result->expected)
            || $finding->observed_value !== self::clip($result->observed);
    }

    private function reopen(WebsiteFinding $finding): void
    {
        if ($finding->review_status !== WebsiteFinding::REVIEW_OPEN) {
            $finding->review_status = WebsiteFinding::REVIEW_OPEN;
            $finding->reviewed_at = null;
            $finding->reviewed_by_user_id = null;
            $finding->review_note = trim('Reopened automatically: the finding changed or recurred after review.'
                .($finding->review_note ? ' Previous note: '.$finding->review_note : ''));
        }
    }

    /**
     * @return array<string, mixed>
     */
    private static function context(CheckResult $result): array
    {
        return [
            'page_key' => $result->pageKey,
            'evidence' => $result->evidence,
        ];
    }

    private static function clip(?string $value): ?string
    {
        return $value === null ? null : mb_substr($value, 0, 250);
    }

    private static function normalise(string $value): string
    {
        $plain = strtolower(preg_replace('/[^A-Za-z0-9]/', '', $value) ?? $value);

        return str_starts_with($plain, 'gbp') ? substr($plain, 3) : $plain;
    }
}
