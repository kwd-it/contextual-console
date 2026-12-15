<?php

namespace App\Http\Controllers;

use App\Core\Models\MonitoredSource;
use App\Core\Models\WebsiteFinding;
use App\Core\Models\WebsiteInspectionRun;
use App\Core\Models\WebsiteMonitor;
use App\Core\Models\WebsitePageCapture;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Website integrity findings, inspections and evidence for the existing authenticated audience.
 * Review works like dataset issues: any signed-in user may acknowledge, suppress or reopen.
 */
class WebsiteIntegrityController extends Controller
{
    /** @var list<string> */
    public const VIEWS = ['current', 'reported', 'all'];

    public function index(Request $request): View
    {
        $sourceId = $request->integer('source') ?: null;
        $view = in_array($request->query('view'), self::VIEWS, true) ? (string) $request->query('view') : 'current';
        $severity = in_array($request->query('severity'), [WebsiteFinding::SEVERITY_ERROR, WebsiteFinding::SEVERITY_WARNING, WebsiteFinding::SEVERITY_INFO], true)
            ? (string) $request->query('severity')
            : null;
        $review = in_array($request->query('review'), WebsiteFinding::REVIEW_STATUSES, true) ? (string) $request->query('review') : null;

        $monitors = WebsiteMonitor::query()
            ->with('monitoredSource')
            ->when($sourceId !== null, fn ($q) => $q->where('monitored_source_id', $sourceId))
            ->orderBy('monitored_source_id')
            ->get();

        // Coverage is the latest full inspection; a later targeted inspection is shown beside it, never
        // in its place.
        $latestRuns = WebsiteInspectionRun::query()
            ->whereIn('id', WebsiteInspectionRun::query()
                ->fullCoverage()
                ->selectRaw('max(id)')
                ->groupBy('monitored_source_id'))
            ->get()
            ->keyBy('monitored_source_id');

        $latestTargetedRuns = WebsiteInspectionRun::query()
            ->whereIn('id', WebsiteInspectionRun::query()
                ->where('scope', WebsiteInspectionRun::SCOPE_TARGETED)
                ->selectRaw('max(id)')
                ->groupBy('monitored_source_id'))
            ->get()
            ->keyBy('monitored_source_id')
            ->filter(fn (WebsiteInspectionRun $run) => $run->id > (int) ($latestRuns->get($run->monitored_source_id)?->id ?? 0));

        $findingsQuery = WebsiteFinding::query()
            ->with('monitoredSource')
            ->when($sourceId !== null, fn ($q) => $q->where('monitored_source_id', $sourceId))
            ->when($view === 'current', fn ($q) => $q->current())
            ->when($view === 'reported', fn ($q) => $q->reportable())
            ->when($severity !== null, fn ($q) => $q->where('severity', $severity))
            ->when($review !== null, fn ($q) => $q->where('review_status', $review));

        $summary = (clone $findingsQuery)
            ->selectRaw('monitored_source_id, rule, severity, count(*) as total')
            ->groupBy('monitored_source_id', 'rule', 'severity')
            ->orderBy('monitored_source_id')
            ->get();

        $findings = $findingsQuery
            ->orderByRaw("case severity when 'error' then 0 when 'warning' then 1 else 2 end")
            ->orderBy('monitored_source_id')
            ->orderBy('rule')
            ->orderBy('entity_label')
            ->paginate(50)
            ->withQueryString();

        return view('website-integrity.index', [
            'enabled' => (bool) config('website_integrity.enabled'),
            'monitors' => $monitors,
            'latestRuns' => $latestRuns,
            'latestTargetedRuns' => $latestTargetedRuns,
            'summary' => $summary,
            'findings' => $findings,
            'sources' => MonitoredSource::query()->whereIn('id', WebsiteMonitor::query()->select('monitored_source_id'))->orderBy('name')->get(),
            'filters' => ['source' => $sourceId, 'view' => $view, 'severity' => $severity, 'review' => $review],
        ]);
    }

    public function showFinding(WebsiteFinding $finding): View
    {
        $finding->load(['monitoredSource', 'lastCapture', 'lastRun', 'reviewedBy']);

        return view('website-integrity.finding', [
            'finding' => $finding,
            'observations' => $finding->observations()->latest('observed_at')->latest('id')->limit(60)->get(),
        ]);
    }

    public function updateFinding(Request $request, WebsiteFinding $finding): RedirectResponse
    {
        $validated = $request->validate([
            'review_status' => ['required', 'string', Rule::in(WebsiteFinding::REVIEW_STATUSES)],
            'review_note' => ['nullable', 'string', 'max:2000'],
        ]);

        $note = trim((string) ($validated['review_note'] ?? ''));

        $finding->update([
            'review_status' => $validated['review_status'],
            'review_note' => $note !== '' ? $note : null,
            'reviewed_by_user_id' => $request->user()?->id,
            'reviewed_at' => now(),
        ]);

        return redirect()
            ->route('website-integrity.findings.show', $finding)
            ->with('status', 'Review saved.');
    }

    public function showRun(WebsiteInspectionRun $run): View
    {
        $run->load('monitoredSource');

        return view('website-integrity.run', [
            'run' => $run,
            'captures' => $run->captures()->orderBy('page_key')->orderBy('attempt')->get()->groupBy('page_key'),
            'transitions' => $run->observations()
                ->whereNotNull('transition')
                ->with('finding')
                ->orderBy('id')
                ->get(),
        ]);
    }

    public function showCapture(WebsitePageCapture $capture): View
    {
        $capture->load(['run', 'monitoredSource']);

        return view('website-integrity.capture', ['capture' => $capture]);
    }
}
