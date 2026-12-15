<!doctype html>
<html lang="en">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <title>Contextual Console - Website integrity</title>
        @include('sources._dashboard-styles')
    </head>
    <body>
        @php
            use App\Support\WebsiteIntegrityDisplay as Display;
            use App\Support\DisplayTimestamp;
            use App\Core\Models\WebsiteFinding;
        @endphp
        <div class="cc-page">
            @include('sources._dashboard-nav')

            <header class="cc-page-header">
                <h1 class="cc-page-title">@include('sources._dashboard-icon', ['name' => 'website'])<span>Website integrity</span></h1>
                <p class="cc-page-sub">Public pages rendered in a headless browser and checked against the visible page, WordPress plot data and the monitor configuration. This does not show what search engines have indexed.</p>
            </header>

            @if (session('status'))
                <p class="cc-flash" role="status">{{ session('status') }}</p>
            @endif

            @if (! $enabled)
                <p class="cc-flash" role="status" data-test="website-integrity-disabled">Website integrity monitoring is switched off for this installation. Existing findings are shown below; no inspections run until it is switched on.</p>
            @endif

            <section class="cc-card" aria-labelledby="hdr-wi-coverage">
                <div class="cc-card-header">
                    <h2 class="cc-card-title" id="hdr-wi-coverage">@include('sources._dashboard-icon', ['name' => 'run'])<span>Monitored sites</span></h2>
                    <p class="cc-card-desc">Latest full inspection per site; a targeted inspection of selected pages is shown beside it but does not count as coverage. Observation mode records findings without reporting them in the daily summary.</p>
                </div>
                <div class="cc-card-body">
                    @if ($monitors->isEmpty())
                        <p class="muted cc-empty" data-test="website-integrity-no-monitors">No website monitors are configured. See docs/WEBSITE-INTEGRITY.md.</p>
                    @else
                        <table class="cc-table" data-test="website-integrity-monitors">
                            <thead>
                                <tr>
                                    <th>Site</th>
                                    <th>Monitoring</th>
                                    <th>Latest full inspection</th>
                                    <th>Pages</th>
                                    <th>Checks</th>
                                    <th>Plot data</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($monitors as $monitor)
                                    @php
                                        $run = $latestRuns->get($monitor->monitored_source_id);
                                        $targetedRun = $latestTargetedRuns->get($monitor->monitored_source_id);
                                    @endphp
                                    <tr>
                                        <td>
                                            <a href="{{ route('website-integrity.index', ['source' => $monitor->monitored_source_id]) }}">{{ $monitor->monitoredSource?->display_label }}</a>
                                            <div class="cc-details muted mono">{{ $monitor->monitoredSource?->key }}</div>
                                        </td>
                                        <td>
                                            <span class="cc-badge {{ $monitor->enabled ? 'cc-badge--ok' : 'cc-badge--neutral' }}">{{ $monitor->enabled ? 'Enabled' : 'Disabled' }}</span>
                                            <div class="cc-details muted">{{ $monitor->mode === 'report' ? 'Reported in daily summary' : 'Observation only' }}</div>
                                        </td>
                                        <td>
                                            @if ($run !== null)
                                                <a href="{{ route('website-integrity.runs.show', $run) }}"><span class="cc-badge {{ Display::runBadge($run->status) }}">{{ ucfirst($run->status) }}</span></a>
                                                <div class="cc-details muted mono cc-time">{{ DisplayTimestamp::format($run->finished_at ?? $run->started_at) }}</div>
                                            @else
                                                <span class="muted">No full inspection yet</span>
                                            @endif
                                            @if ($targetedRun !== null)
                                                <div class="cc-details muted" data-test="website-integrity-targeted-run">
                                                    {{ $run !== null ? 'Since then' : 'Latest' }}: <a href="{{ route('website-integrity.runs.show', $targetedRun) }}">targeted inspection</a> of {{ (int) $targetedRun->pages_planned }} {{ Str::plural('page', (int) $targetedRun->pages_planned) }}, {{ $targetedRun->status }} (not counted as coverage)
                                                </div>
                                            @endif
                                        </td>
                                        <td class="mono">
                                            @if ($run !== null)
                                                {{ (int) $run->pages_inspected }} / {{ (int) $run->pages_planned }}
                                                @if ((int) $run->pages_failed > 0)
                                                    <div class="cc-details muted">{{ (int) $run->pages_failed }} failed</div>
                                                @endif
                                            @else
                                                -
                                            @endif
                                        </td>
                                        <td class="mono">
                                            @if ($run !== null)
                                                {{ (int) $run->checks_passed }} passed, {{ (int) $run->checks_failed }} failed, {{ (int) $run->checks_inconclusive }} inconclusive
                                            @else
                                                -
                                            @endif
                                        </td>
                                        <td>{{ $run !== null ? Display::feed($run->feed_status) : '-' }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    @endif
                </div>
            </section>

            <section class="cc-card" aria-labelledby="hdr-wi-findings">
                <div class="cc-card-header">
                    <h2 class="cc-card-title" id="hdr-wi-findings">@include('sources._dashboard-icon', ['name' => 'issue'])<span>Findings</span></h2>
                    <p class="cc-card-desc">One finding per development, check and field, updated in place by each inspection. A finding is reported only after it is confirmed by a second observation; recovery is verified the same way.</p>
                </div>
                <form class="cc-filter-form" method="get" action="{{ route('website-integrity.index') }}" aria-label="Filter findings">
                    <div class="cc-filter-form__fields">
                        <label>
                            Site
                            <select name="source">
                                <option value="">All sites</option>
                                @foreach ($sources as $s)
                                    <option value="{{ $s->id }}" @selected($filters['source'] === $s->id)>{{ $s->display_label }}</option>
                                @endforeach
                            </select>
                        </label>
                        <label>
                            Show
                            <select name="view">
                                <option value="current" @selected($filters['view'] === 'current')>Current (including awaiting verification)</option>
                                <option value="reported" @selected($filters['view'] === 'reported')>Confirmed and open</option>
                                <option value="all" @selected($filters['view'] === 'all')>All, including resolved</option>
                            </select>
                        </label>
                        <label>
                            Severity
                            <select name="severity">
                                <option value="">All severities</option>
                                @foreach (['error', 'warning', 'info'] as $opt)
                                    <option value="{{ $opt }}" @selected($filters['severity'] === $opt)>{{ $opt }}</option>
                                @endforeach
                            </select>
                        </label>
                        <label>
                            Review
                            <select name="review">
                                <option value="">Any review status</option>
                                @foreach (WebsiteFinding::REVIEW_STATUSES as $opt)
                                    <option value="{{ $opt }}" @selected($filters['review'] === $opt)>{{ ucfirst($opt) }}</option>
                                @endforeach
                            </select>
                        </label>
                    </div>
                    <div class="cc-filter-form__actions">
                        <button type="submit">Apply filters</button>
                        <a class="cc-filter-form__clear" href="{{ route('website-integrity.index') }}">Clear filters</a>
                    </div>
                </form>
                <div class="cc-card-body">
                    @if ($summary->isNotEmpty())
                        <table class="cc-table" data-test="website-integrity-summary">
                            <thead>
                                <tr>
                                    <th>Site</th>
                                    <th>Check</th>
                                    <th>Severity</th>
                                    <th>Developments</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($summary as $row)
                                    <tr>
                                        <td>{{ $sources->firstWhere('id', $row->monitored_source_id)?->display_label ?? $row->monitored_source_id }}</td>
                                        <td>{{ Display::rule($row->rule) }}</td>
                                        <td>@include('sources._dashboard-severity-badge', ['severity' => $row->severity, 'label' => $row->severity])</td>
                                        <td class="mono">{{ (int) $row->total }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    @endif

                    @if ($findings->isEmpty())
                        <p class="muted cc-empty" data-test="website-integrity-findings-empty">No findings match the current filters.</p>
                    @else
                        <table class="cc-table" data-test="website-integrity-findings">
                            <thead>
                                <tr>
                                    <th>Severity</th>
                                    <th>Development</th>
                                    <th>Finding</th>
                                    <th>Observed / expected</th>
                                    <th>State</th>
                                    <th>Last seen</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($findings as $finding)
                                    <tr>
                                        <td>@include('sources._dashboard-severity-badge', ['severity' => $finding->severity, 'label' => $finding->severity])</td>
                                        <td>
                                            {{ $finding->entity_label }}
                                            <div class="cc-details muted">{{ $finding->monitoredSource?->display_label }}</div>
                                        </td>
                                        <td>
                                            <a href="{{ route('website-integrity.findings.show', $finding) }}">{{ Display::rule($finding->rule) }}</a>
                                            <div class="cc-details muted">{{ $finding->message }}</div>
                                        </td>
                                        <td class="mono">
                                            {{ $finding->observed_value ?? '-' }}
                                            <div class="cc-details muted">expected {{ $finding->expected_value ?? '-' }}</div>
                                        </td>
                                        <td>
                                            <span class="cc-badge {{ Display::stateBadge($finding->state) }}">{{ $finding->stateLabel() }}</span>
                                            @if ($finding->review_status !== WebsiteFinding::REVIEW_OPEN)
                                                <div class="cc-details muted">{{ ucfirst($finding->review_status) }}</div>
                                            @endif
                                            @if ($finding->excepted)
                                                <div class="cc-details muted">Intentional exception</div>
                                            @endif
                                        </td>
                                        <td class="mono cc-time">{{ DisplayTimestamp::format($finding->last_detected_at ?? $finding->last_evaluated_at) }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                        @if ($findings->hasPages())
                            {{ $findings->links('vendor.pagination.cc') }}
                        @endif
                    @endif
                </div>
            </section>
        </div>
    </body>
</html>
