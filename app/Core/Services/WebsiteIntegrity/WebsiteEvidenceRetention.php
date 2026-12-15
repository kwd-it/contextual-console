<?php

namespace App\Core\Services\WebsiteIntegrity;

use App\Core\Models\WebsiteFinding;
use App\Core\Models\WebsiteFindingObservation;
use App\Core\Models\WebsitePageCapture;
use Carbon\CarbonInterface;

/**
 * Keeps evidence proportionate: page captures and routine observations older than the retention
 * period are removed. A finding's latest capture and every observation that changed a finding's
 * state are kept for as long as the finding exists.
 */
final class WebsiteEvidenceRetention
{
    /**
     * @return array{captures: int, observations: int}
     */
    public function prune(CarbonInterface $now): array
    {
        $days = max(7, (int) config('website_integrity.evidence.retention_days', 90));
        $cutoff = $now->copy()->subDays($days);

        $captures = WebsitePageCapture::query()
            ->where('captured_at', '<', $cutoff)
            ->whereNotIn('id', WebsiteFinding::query()->select('last_capture_id')->whereNotNull('last_capture_id'))
            ->delete();

        $observations = WebsiteFindingObservation::query()
            ->where('observed_at', '<', $cutoff)
            ->whereNull('transition')
            ->delete();

        return ['captures' => (int) $captures, 'observations' => (int) $observations];
    }
}
