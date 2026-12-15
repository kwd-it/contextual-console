<?php

namespace App\Core\Services\WebsiteIntegrity;

/**
 * Run-level evidence a suite gathered before evaluating pages, with the feed status recorded on
 * the run so coverage reporting can show it independently of the plot ingest's own health.
 */
final class SuitePreparation
{
    /**
     * @param  array<string, mixed>  $notes
     */
    public function __construct(
        public readonly mixed $data = null,
        public readonly ?int $plotSnapshotId = null,
        public readonly ?string $feedStatus = null,
        public readonly array $notes = [],
    ) {}
}
