<?php

namespace App\Core\Services\WebsiteIntegrity;

/**
 * Result of one browser batch. A batch-level error (runtime missing, browser launch failure,
 * timeout) leaves pages without a result; those pages count as failed, never as passing.
 */
final class RenderBatch
{
    /**
     * @param  array<string, RenderedPage>  $pages  Keyed by page key.
     */
    public function __construct(
        public readonly array $pages,
        public readonly ?string $error = null,
        public readonly ?string $browserVersion = null,
        public readonly int $durationMs = 0,
    ) {}

    public function page(string $key): ?RenderedPage
    {
        return $this->pages[$key] ?? null;
    }
}
