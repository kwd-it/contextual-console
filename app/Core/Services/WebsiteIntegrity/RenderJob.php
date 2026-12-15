<?php

namespace App\Core\Services\WebsiteIntegrity;

/**
 * One browser batch: the pages to render and the network policy that applies to them.
 */
final class RenderJob
{
    /**
     * @param  list<array{key: string, url: string, selectors: array<string, string>}>  $pages
     * @param  list<string>  $allowedHosts  Hosts any GET request may reach (the monitored site).
     * @param  list<string>  $allowedScriptHosts  Hosts that may serve scripts only (for example a tag manager).
     * @param  list<string>  $requiredScriptPrefixes  Script URLs that must load for a render to count as complete.
     * @param  list<string>  $blockedUrlPatterns  URL fragments refused even on allowed hosts.
     */
    public function __construct(
        public readonly array $pages,
        public readonly array $allowedHosts,
        public readonly array $allowedScriptHosts = [],
        public readonly array $requiredScriptPrefixes = [],
        public readonly array $blockedUrlPatterns = [],
    ) {}

    /**
     * @param  list<string>  $keys
     */
    public function onlyPages(array $keys): self
    {
        return new self(
            array_values(array_filter($this->pages, fn (array $page) => in_array($page['key'], $keys, true))),
            $this->allowedHosts,
            $this->allowedScriptHosts,
            $this->requiredScriptPrefixes,
            $this->blockedUrlPatterns,
        );
    }
}
