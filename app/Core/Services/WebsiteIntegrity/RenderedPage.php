<?php

namespace App\Core\Services\WebsiteIntegrity;

/**
 * What the inspector captured for one page. Arrays mirror the inspector's JSON output.
 */
final class RenderedPage
{
    /**
     * @param  array<string, mixed>|null  $original  Server-delivered document: jsonld blocks, extracts, hash, bytes.
     * @param  array<string, mixed>|null  $rendered  Rendered document: jsonld blocks, extracts, meta, hash, bytes.
     * @param  list<array<string, mixed>>  $redirects
     * @param  list<array{prefix: string, loaded: bool, status: int|null}>  $requiredScripts
     * @param  array<string, mixed>  $blocked
     * @param  array<string, int>  $timings
     */
    public function __construct(
        public readonly string $key,
        public readonly string $url,
        public readonly bool $ok,
        public readonly ?string $finalUrl = null,
        public readonly ?int $status = null,
        public readonly ?string $failureType = null,
        public readonly ?string $failureMessage = null,
        public readonly bool $settled = false,
        public readonly ?array $original = null,
        public readonly ?array $rendered = null,
        public readonly array $redirects = [],
        public readonly array $requiredScripts = [],
        public readonly array $blocked = [],
        public readonly array $timings = [],
        public readonly int $consoleErrors = 0,
    ) {}

    /**
     * @param  array<string, mixed>  $line
     */
    public static function fromInspectorLine(array $line): self
    {
        $failure = is_array($line['failure'] ?? null) ? $line['failure'] : null;

        return new self(
            key: (string) ($line['key'] ?? ''),
            url: (string) ($line['url'] ?? ''),
            ok: ($line['outcome'] ?? null) === 'ok',
            finalUrl: is_string($line['final_url'] ?? null) ? $line['final_url'] : null,
            status: is_int($line['status'] ?? null) ? $line['status'] : null,
            failureType: is_string($failure['type'] ?? null) ? $failure['type'] : null,
            failureMessage: is_string($failure['message'] ?? null) ? $failure['message'] : null,
            settled: ($line['settled'] ?? false) === true,
            original: is_array($line['original'] ?? null) ? $line['original'] : null,
            rendered: is_array($line['rendered'] ?? null) ? $line['rendered'] : null,
            redirects: is_array($line['redirects'] ?? null) ? array_values($line['redirects']) : [],
            requiredScripts: is_array($line['required_scripts'] ?? null) ? array_values($line['required_scripts']) : [],
            blocked: is_array($line['blocked'] ?? null) ? $line['blocked'] : [],
            timings: is_array($line['timings'] ?? null) ? array_map('intval', $line['timings']) : [],
            consoleErrors: (int) ($line['console_errors'] ?? 0),
        );
    }

    public static function failed(string $key, string $url, string $type, string $message): self
    {
        return new self(key: $key, url: $url, ok: false, failureType: $type, failureMessage: $message);
    }

    /**
     * Every required script loaded, the document stopped changing before the settle timeout and no
     * structured data evidence was cut short.
     */
    public function renderComplete(): bool
    {
        if (! $this->ok || ! $this->settled || $this->evidenceTruncated()) {
            return false;
        }

        foreach ($this->requiredScripts as $script) {
            if (($script['loaded'] ?? false) !== true) {
                return false;
            }
        }

        return true;
    }

    /**
     * Structured data evidence was cut short: a block exceeded the size limit or the page had more
     * blocks than the evidence limit. Checks must not conclude anything is missing.
     */
    public function evidenceTruncated(): bool
    {
        foreach ([$this->rendered, $this->original] as $document) {
            if (! is_array($document)) {
                continue;
            }
            $blocks = array_values((array) ($document['jsonld'] ?? []));
            if (isset($document['jsonld_total']) && (int) $document['jsonld_total'] > count($blocks)) {
                return true;
            }
            foreach ($blocks as $block) {
                if (is_array($block) && ($block['truncated'] ?? false) === true) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Why the render is incomplete, or null when complete.
     */
    public function incompleteReason(): ?string
    {
        if (! $this->ok) {
            return 'page_failed';
        }

        if ($this->evidenceTruncated()) {
            return 'evidence_truncated';
        }

        foreach ($this->requiredScripts as $script) {
            if (($script['loaded'] ?? false) !== true) {
                return 'required_script_missing';
            }
        }

        return $this->settled ? null : 'render_incomplete';
    }

    /**
     * @return list<array{text: string|null, bytes?: int, truncated?: bool}>
     */
    public function renderedJsonLd(): array
    {
        return array_values((array) ($this->rendered['jsonld'] ?? []));
    }

    /**
     * @return list<array{text: string|null, bytes?: int, truncated?: bool}>
     */
    public function originalJsonLd(): array
    {
        return array_values((array) ($this->original['jsonld'] ?? []));
    }

    /**
     * @return array{selector?: string, total?: int, matches?: list<array{text: string, visible: bool|null}>, invalid?: bool}|null
     */
    public function renderedExtract(string $name): ?array
    {
        $extract = $this->rendered['extracts'][$name] ?? null;

        return is_array($extract) ? $extract : null;
    }

    /**
     * @return array{selector?: string, total?: int, matches?: list<array{text: string, visible: bool|null}>, invalid?: bool}|null
     */
    public function originalExtract(string $name): ?array
    {
        $extract = $this->original['extracts'][$name] ?? null;

        return is_array($extract) ? $extract : null;
    }
}
