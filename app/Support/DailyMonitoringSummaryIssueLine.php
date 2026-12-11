<?php

namespace App\Support;

/**
 * One example issue inside a digest issue group, with its investigation link.
 */
final class DailyMonitoringSummaryIssueLine
{
    public function __construct(
        public readonly string $severity,
        public readonly ?string $issueType,
        public readonly string $message,
        public readonly ?string $transition,
        public readonly ?string $entityLabel = null,
        public readonly ?string $issueShowUrl = null,
    ) {}

    /**
     * Compact label for an example, for example "Plot 1042 (available -> reserved)".
     */
    public function label(): string
    {
        $label = $this->entityLabel ?? trim($this->message);

        if ($this->transition !== null) {
            $label .= ' ('.$this->transition.')';
        }

        return $label;
    }
}
