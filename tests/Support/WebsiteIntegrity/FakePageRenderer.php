<?php

namespace Tests\Support\WebsiteIntegrity;

use App\Core\Services\WebsiteIntegrity\PageRenderer;
use App\Core\Services\WebsiteIntegrity\RenderBatch;
use App\Core\Services\WebsiteIntegrity\RenderedPage;
use App\Core\Services\WebsiteIntegrity\RenderJob;

/**
 * Test renderer: returns prepared pages instead of starting a browser. A page may be a
 * RenderedPage or a callable receiving the attempt number for that page (1, 2, ...).
 */
final class FakePageRenderer implements PageRenderer
{
    /** @var array<string, RenderedPage|callable(int): RenderedPage> */
    public array $pages = [];

    /** @var list<list<string>> Page keys requested per render call. */
    public array $calls = [];

    public ?string $batchError = null;

    /** @var array<string, int> */
    private array $attempts = [];

    /**
     * @param  RenderedPage|callable(int): RenderedPage  $page
     */
    public function set(string $key, RenderedPage|callable $page): self
    {
        $this->pages[$key] = $page;

        return $this;
    }

    public function render(RenderJob $job): RenderBatch
    {
        $keys = array_map(fn (array $p) => $p['key'], $job->pages);
        $this->calls[] = $keys;

        $pages = [];
        foreach ($job->pages as $spec) {
            $key = $spec['key'];
            $this->attempts[$key] = ($this->attempts[$key] ?? 0) + 1;
            $page = $this->pages[$key] ?? null;

            if ($page === null) {
                continue;
            }

            $pages[$key] = $page instanceof RenderedPage ? $page : $page($this->attempts[$key]);
        }

        return new RenderBatch(pages: $pages, error: $this->batchError, browserVersion: 'fake', durationMs: 5);
    }

    public function resetAttempts(): void
    {
        $this->attempts = [];
        $this->calls = [];
    }
}
