<?php

namespace App\Core\Services\WebsiteIntegrity;

use App\Core\Models\WebsiteFinding;

/**
 * Pure state transitions for a website finding, kept apart from persistence so the rules can be
 * read and tested in one place.
 *
 * - A failure creates (or reopens) an unverified finding. It is confirmed (active) after at least
 *   two consecutive conclusive failures, and, when the failure depends on independent evidence
 *   such as a plot snapshot, after failures against enough distinct pieces of that evidence.
 * - An unverified finding that passes becomes transient: never reported.
 * - An active finding that passes is recovering; a second consecutive pass resolves it.
 * - A resolved finding that fails again is a recurrence once re-confirmed.
 * - Inconclusive results change nothing.
 */
final class FindingStateMachine
{
    public const TRANSITION_DETECTED = 'detected';

    public const TRANSITION_CONFIRMED = 'confirmed';

    public const TRANSITION_NOT_CONFIRMED = 'not_confirmed';

    public const TRANSITION_RECOVERING = 'recovering';

    public const TRANSITION_RESOLVED = 'resolved';

    public const TRANSITION_RELAPSED = 'relapsed';

    public const TRANSITION_REAPPEARED = 'reappeared';

    public const TRANSITION_RECURRED = 'recurred';

    public const TRANSITION_CHANGED = 'changed';

    public const TRANSITION_RETIRED = 'retired';

    /**
     * @param  array{state: string|null, failure_streak: int, pass_streak: int, tokens: list<string>, recurring: bool}  $current
     *                                                                                                                            state null means no finding exists yet.
     * @return array{state: string|null, failure_streak: int, pass_streak: int, tokens: list<string>, recurring: bool, transition: string|null, confirmed_now: bool, recurred_now: bool}
     */
    public static function next(array $current, CheckResult $result): array
    {
        $next = $current + ['transition' => null, 'confirmed_now' => false, 'recurred_now' => false];
        $next['transition'] = null;
        $next['confirmed_now'] = false;
        $next['recurred_now'] = false;

        if ($result->isInconclusive()) {
            return $next;
        }

        $state = $current['state'];

        if ($result->isPass()) {
            if ($state === null) {
                return $next;
            }

            $next['failure_streak'] = 0;
            $next['tokens'] = [];
            $next['pass_streak'] = $current['pass_streak'] + 1;

            switch ($state) {
                case WebsiteFinding::STATE_UNVERIFIED:
                    $next['state'] = WebsiteFinding::STATE_TRANSIENT;
                    $next['recurring'] = false;
                    $next['transition'] = self::TRANSITION_NOT_CONFIRMED;
                    break;
                case WebsiteFinding::STATE_ACTIVE:
                    $next['state'] = WebsiteFinding::STATE_RECOVERING;
                    $next['pass_streak'] = 1;
                    $next['transition'] = self::TRANSITION_RECOVERING;
                    break;
                case WebsiteFinding::STATE_RECOVERING:
                    if ($next['pass_streak'] >= 2) {
                        $next['state'] = WebsiteFinding::STATE_RESOLVED;
                        $next['transition'] = self::TRANSITION_RESOLVED;
                    }
                    break;
            }

            return $next;
        }

        // Failure.
        $token = $result->verificationToken;
        $next['pass_streak'] = 0;

        switch ($state) {
            case null:
            case WebsiteFinding::STATE_TRANSIENT:
            case WebsiteFinding::STATE_RETIRED:
            case WebsiteFinding::STATE_RESOLVED:
                $next['state'] = WebsiteFinding::STATE_UNVERIFIED;
                $next['failure_streak'] = 1;
                $next['tokens'] = $token !== null ? [$token] : [];
                $next['recurring'] = $state === WebsiteFinding::STATE_RESOLVED;
                $next['transition'] = $state === WebsiteFinding::STATE_RESOLVED ? self::TRANSITION_REAPPEARED : self::TRANSITION_DETECTED;

                return $next;

            case WebsiteFinding::STATE_UNVERIFIED:
                $next['failure_streak'] = $current['failure_streak'] + 1;
                $tokens = $current['tokens'];
                if ($token !== null && ! in_array($token, $tokens, true)) {
                    $tokens[] = $token;
                }
                $next['tokens'] = array_slice($tokens, -10);

                $enoughEvidence = $token === null || count($next['tokens']) >= max(1, $result->requiredDistinctTokens);
                if ($next['failure_streak'] >= 2 && $enoughEvidence) {
                    $next['state'] = WebsiteFinding::STATE_ACTIVE;
                    $next['confirmed_now'] = true;
                    $next['recurred_now'] = $current['recurring'];
                    $next['recurring'] = false;
                    $next['transition'] = $current['recurring'] ? self::TRANSITION_RECURRED : self::TRANSITION_CONFIRMED;
                }

                return $next;

            case WebsiteFinding::STATE_RECOVERING:
                $next['state'] = WebsiteFinding::STATE_ACTIVE;
                $next['failure_streak'] = 1;
                $next['transition'] = self::TRANSITION_RELAPSED;

                return $next;

            default: // active
                $next['failure_streak'] = $current['failure_streak'] + 1;

                return $next;
        }
    }

    /**
     * Whether rendering the page again now and getting the same result would move the finding
     * forward (confirm it, or verify its recovery). Used to decide which pages to re-check.
     *
     * @param  array{state: string|null, failure_streak: int, pass_streak: int, tokens: list<string>, recurring: bool}  $current
     */
    public static function recheckWouldAdvance(array $current, CheckResult $result): bool
    {
        if ($result->isInconclusive() || $current['state'] === null) {
            return false;
        }

        $again = self::next($current, $result);

        return $again['state'] !== $current['state']
            && in_array($again['state'], [WebsiteFinding::STATE_ACTIVE, WebsiteFinding::STATE_RESOLVED], true);
    }
}
