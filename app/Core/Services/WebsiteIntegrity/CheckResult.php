<?php

namespace App\Core\Services\WebsiteIntegrity;

/**
 * The outcome of one check for one entity on one page in one attempt.
 *
 * - fail: a discrepancy, with a kind (mismatch, missing, unexpected, conflicting, invalid) and severity;
 * - pass: the evidence was complete and consistent (evidence for recovery);
 * - inconclusive: the evidence was unavailable, incomplete or ambiguous. Never resolves a finding.
 */
final class CheckResult
{
    public const OUTCOME_FAIL = 'fail';

    public const OUTCOME_PASS = 'pass';

    public const OUTCOME_INCONCLUSIVE = 'inconclusive';

    /**
     * @param  array<string, mixed>  $evidence
     * @param  string|null  $verificationToken  Identifies the independent evidence behind a failure
     *                                          (for example the plot snapshot used). When set, the
     *                                          finding is confirmed only after failures against
     *                                          $requiredDistinctTokens different tokens.
     */
    public function __construct(
        public readonly string $entityType,
        public readonly string $entityKey,
        public readonly string $entityLabel,
        public readonly string $rule,
        public readonly ?string $field,
        public readonly string $outcome,
        public readonly string $pageKey,
        public readonly ?string $pageUrl,
        public readonly ?string $kind = null,
        public readonly ?string $severity = null,
        public readonly ?string $message = null,
        public readonly ?string $expected = null,
        public readonly ?string $expectedOrigin = null,
        public readonly ?string $observed = null,
        public readonly ?string $observedOrigin = null,
        public readonly ?string $reason = null,
        public readonly array $evidence = [],
        public readonly ?string $verificationToken = null,
        public readonly int $requiredDistinctTokens = 1,
    ) {}

    /**
     * The same check, downgraded to inconclusive: used when the evidence it came from cannot be trusted
     * to move a finding (for example a browser batch that ended in an error).
     */
    public function asInconclusive(string $reason): self
    {
        return new self(
            $this->entityType, $this->entityKey, $this->entityLabel, $this->rule, $this->field,
            self::OUTCOME_INCONCLUSIVE, $this->pageKey, $this->pageUrl,
            reason: $reason,
            evidence: $this->evidence,
        );
    }

    public function identity(): string
    {
        return implode('|', [$this->entityType.':'.$this->entityKey, $this->rule, (string) $this->field]);
    }

    public function isFail(): bool
    {
        return $this->outcome === self::OUTCOME_FAIL;
    }

    public function isPass(): bool
    {
        return $this->outcome === self::OUTCOME_PASS;
    }

    public function isInconclusive(): bool
    {
        return $this->outcome === self::OUTCOME_INCONCLUSIVE;
    }
}
