<?php

namespace App\Core\Services\WebsiteIntegrity;

/**
 * JSON-LD from one rendered page, with each block's origin relative to the server-delivered HTML:
 *
 * - server: the same block text was in the original response;
 * - modified: a block of the same kind was in the original response, but a script changed its text;
 * - injected: the block exists only after scripts ran.
 *
 * Blocks are flattened into nodes (arrays, @graph and nested objects). Origin is evidence for the
 * operator; checks read values from the rendered document, which is what a rendering crawler sees.
 */
final class StructuredDataDocument
{
    public const ORIGIN_SERVER = 'server';

    public const ORIGIN_MODIFIED = 'modified';

    public const ORIGIN_INJECTED = 'injected';

    private const MAX_DEPTH = 8;

    private const MAX_NODES = 2000;

    /** @var list<array{index: int, origin: string, valid: bool, error: string|null, text: string|null, bytes: int, truncated: bool}> */
    private array $blocks = [];

    /** @var list<array{block: int, origin: string, path: string, depth: int, types: list<string>, id: string|null, data: array<string, mixed>}> */
    private array $nodes = [];

    /** @var array<string, array<string, mixed>> */
    private array $nodesById = [];

    private int $removedServerBlocks = 0;

    /**
     * @param  list<array<string, mixed>>  $originalBlocks  Blocks from the server-delivered HTML.
     * @param  list<array<string, mixed>>  $renderedBlocks  Blocks from the rendered document.
     */
    public function __construct(array $originalBlocks, array $renderedBlocks)
    {
        $originalTexts = array_map(fn (array $b) => self::normaliseText($b['text'] ?? null), array_values($originalBlocks));
        $originalDecoded = array_map(fn (?string $t) => $t === null ? null : self::decode($t)[0], $originalTexts);
        $matchedOriginal = [];

        $renderedTexts = array_map(fn (array $b) => self::normaliseText($b['text'] ?? null), array_values($renderedBlocks));
        $origins = array_fill(0, count($renderedTexts), self::ORIGIN_INJECTED);

        foreach ($renderedTexts as $i => $text) {
            if ($text === null) {
                continue;
            }
            foreach ($originalTexts as $j => $originalText) {
                if (! isset($matchedOriginal[$j]) && $originalText === $text) {
                    $origins[$i] = self::ORIGIN_SERVER;
                    $matchedOriginal[$j] = true;
                    break;
                }
            }
        }

        foreach ($renderedTexts as $i => $text) {
            if ($origins[$i] !== self::ORIGIN_INJECTED || $text === null) {
                continue;
            }
            $signature = self::signature(self::decode($text)[0]);
            foreach ($originalDecoded as $j => $decoded) {
                if (! isset($matchedOriginal[$j]) && $signature !== null && self::signature($decoded) === $signature) {
                    $origins[$i] = self::ORIGIN_MODIFIED;
                    $matchedOriginal[$j] = true;
                    break;
                }
            }
        }

        $this->removedServerBlocks = count($originalTexts) - count($matchedOriginal);

        foreach ($renderedTexts as $i => $text) {
            $block = $renderedBlocks[$i] ?? [];
            if ($text === null) {
                $this->blocks[] = [
                    'index' => $i,
                    'origin' => $origins[$i],
                    'valid' => false,
                    'error' => ($block['truncated'] ?? false) ? 'Block exceeds the evidence size limit.' : 'Empty block.',
                    'text' => null,
                    'bytes' => (int) ($block['bytes'] ?? 0),
                    'truncated' => ($block['truncated'] ?? false) === true,
                ];

                continue;
            }

            [$decoded, $error] = self::decode($text);
            $this->blocks[] = [
                'index' => $i,
                'origin' => $origins[$i],
                'valid' => $error === null,
                'error' => $error,
                'text' => $text,
                'bytes' => strlen($text),
                'truncated' => false,
            ];

            if ($error === null && is_array($decoded)) {
                $this->collect($decoded, $i, $origins[$i], 'block['.$i.']', 0);
            }
        }
    }

    /**
     * @return list<array{index: int, origin: string, valid: bool, error: string|null, text: string|null, bytes: int, truncated: bool}>
     */
    public function blocks(): array
    {
        return $this->blocks;
    }

    /**
     * @return list<array{block: int, origin: string, path: string, depth: int, types: list<string>, id: string|null, data: array<string, mixed>}>
     */
    public function nodes(): array
    {
        return $this->nodes;
    }

    public function invalidBlockCount(): int
    {
        return count(array_filter($this->blocks, fn (array $b) => ! $b['valid']));
    }

    public function countByOrigin(string $origin): int
    {
        return count(array_filter($this->blocks, fn (array $b) => $b['origin'] === $origin));
    }

    public function removedServerBlockCount(): int
    {
        return $this->removedServerBlocks;
    }

    /**
     * Follow an {"@id": ...} reference to the node it names, when the page defines it.
     */
    public function resolve(mixed $value): mixed
    {
        if (is_array($value) && ! array_is_list($value) && isset($value['@id']) && is_string($value['@id'])) {
            $keys = array_diff(array_keys($value), ['@id']);
            if ($keys === [] && isset($this->nodesById[$value['@id']])) {
                return $this->nodesById[$value['@id']];
            }
        }

        return $value;
    }

    /**
     * @return list<string>
     */
    public static function typesOf(array $node): array
    {
        $type = $node['@type'] ?? [];
        $types = is_array($type) ? $type : [$type];

        return array_values(array_filter(array_map(
            fn ($t) => is_string($t) ? strtolower(trim(preg_replace('~^https?://schema\.org/~i', '', $t) ?? $t)) : '',
            $types,
        ), fn (string $t) => $t !== ''));
    }

    /**
     * @param  array<int|string, mixed>  $value
     */
    private function collect(array $value, int $block, string $origin, string $path, int $depth): void
    {
        if ($depth > self::MAX_DEPTH || count($this->nodes) >= self::MAX_NODES) {
            return;
        }

        if (array_is_list($value)) {
            foreach ($value as $i => $item) {
                if (is_array($item)) {
                    $this->collect($item, $block, $origin, $path.'['.$i.']', $depth);
                }
            }

            return;
        }

        if (isset($value['@graph']) && is_array($value['@graph'])) {
            $this->collect($value['@graph'], $block, $origin, $path.'.@graph', $depth);
        }

        $types = self::typesOf($value);
        if ($types !== []) {
            $id = isset($value['@id']) && is_string($value['@id']) ? trim($value['@id']) : null;
            $node = [
                'block' => $block,
                'origin' => $origin,
                'path' => $path,
                'depth' => $depth,
                'types' => $types,
                'id' => $id !== '' ? $id : null,
                'data' => $value,
            ];
            $this->nodes[] = $node;
            if ($node['id'] !== null && ! isset($this->nodesById[$node['id']])) {
                $this->nodesById[$node['id']] = $value;
            }
        }

        foreach ($value as $key => $child) {
            if ($key === '@graph' || ! is_array($child)) {
                continue;
            }
            $this->collect($child, $block, $origin, $path.'.'.$key, $depth + 1);
        }
    }

    private static function normaliseText(mixed $text): ?string
    {
        if (! is_string($text)) {
            return null;
        }

        $trimmed = trim($text);

        return $trimmed === '' ? null : $trimmed;
    }

    /**
     * @return array{0: mixed, 1: string|null}
     */
    private static function decode(string $text): array
    {
        // Tolerate HTML comment wrappers some generators still emit.
        $clean = preg_replace('/^\s*<!--|-->\s*$/', '', $text) ?? $text;

        try {
            $decoded = json_decode($clean, true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            return [null, 'Invalid JSON: '.$e->getMessage()];
        }

        if (! is_array($decoded)) {
            return [null, 'JSON-LD block is not an object or array.'];
        }

        return [$decoded, null];
    }

    private static function signature(mixed $decoded): ?string
    {
        if (! is_array($decoded)) {
            return null;
        }

        if (array_is_list($decoded)) {
            return 'list:'.count($decoded);
        }

        if (isset($decoded['@graph'])) {
            return 'graph';
        }

        $types = self::typesOf($decoded);
        sort($types);

        return $types === [] ? null : 'type:'.implode(',', $types);
    }
}
