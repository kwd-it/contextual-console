<!doctype html>
<html lang="en">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <title>Contextual Console - Website inspection #{{ $run->id }}</title>
        @include('sources._dashboard-styles')
    </head>
    <body>
        @php
            use App\Support\WebsiteIntegrityDisplay as Display;
            use App\Support\DisplayTimestamp;

            $summary = is_array($run->summary) ? $run->summary : [];
            $pages = is_array($summary['pages'] ?? null) ? $summary['pages'] : [];
            $reasons = is_array($summary['inconclusive_reasons'] ?? null) ? $summary['inconclusive_reasons'] : [];
            $feed = is_array($summary['feed'] ?? null) ? $summary['feed'] : [];
            $duration = $run->finished_at && $run->started_at ? $run->started_at->diffInSeconds($run->finished_at) : null;
        @endphp
        <div class="cc-page">
            @include('sources._dashboard-nav')

            <div class="muted cc-back">
                <a href="{{ route('website-integrity.index', ['source' => $run->monitored_source_id]) }}">Back to website integrity</a>
            </div>

            <header class="cc-page-header">
                <h1 class="cc-page-title" data-test="website-run-title">@include('sources._dashboard-icon', ['name' => 'run'])<span>Website inspection #{{ $run->id }}</span></h1>
                <p class="cc-page-sub">{{ $run->monitoredSource?->display_label }}: {{ (int) $run->pages_inspected }} of {{ (int) $run->pages_planned }} page(s) inspected.</p>
            </header>

            <section class="cc-card" aria-labelledby="hdr-wr-summary">
                <div class="cc-card-header">
                    <h2 class="cc-card-title" id="hdr-wr-summary">@include('sources._dashboard-icon', ['name' => 'run'])<span>Inspection</span></h2>
                    <p class="cc-card-desc">Coverage of this inspection. Pages that could not be inspected leave their findings unchanged.</p>
                </div>
                <div class="cc-card-body">
                    <table class="cc-kv">
                        <tbody>
                            <tr><th>Status</th><td><span class="cc-badge {{ Display::runBadge($run->status) }}" data-test="website-run-status">{{ ucfirst($run->status) }}</span></td></tr>
                            @if ($run->error_message)
                                <tr><th>Problem</th><td>{{ $run->error_message }}</td></tr>
                            @endif
                            <tr><th>Started</th><td class="mono cc-time">{{ DisplayTimestamp::format($run->started_at) }} <span class="muted">({{ $run->trigger }}, {{ $run->mode === 'report' ? 'reported' : 'observation only' }})</span></td></tr>
                            <tr><th>Scope</th><td data-test="website-integrity-run-scope">{{ $run->isTargeted() ? 'Targeted: only the pages listed below. It updates their findings but does not count as monitoring coverage.' : 'Full: every configured page.' }}</td></tr>
                            <tr><th>Duration</th><td class="mono">{{ $duration !== null ? $duration.' s' : '-' }}@if (! empty($summary['render_ms'])) <span class="muted">(browser {{ round($summary['render_ms'] / 1000, 1) }} s)</span>@endif</td></tr>
                            <tr><th>Checks</th><td class="mono">{{ (int) $run->checks_passed }} passed, {{ (int) $run->checks_failed }} failed, {{ (int) $run->checks_inconclusive }} inconclusive</td></tr>
                            <tr>
                                <th>Plot data</th>
                                <td>
                                    {{ Display::feed($run->feed_status) }}
                                    @if (! empty($feed['feed_detail']))
                                        <div class="cc-details muted">{{ $feed['feed_detail'] }}</div>
                                    @endif
                                </td>
                            </tr>
                            @if (! empty($summary['rechecked_pages']))
                                <tr><th>Re-checked</th><td>{{ count($summary['rechecked_pages']) }} page(s) rendered again after {{ (int) ($feed['recheck_delay_seconds'] ?? 0) }} s to verify changes</td></tr>
                            @endif
                            @if (! empty($summary['browser_version']))
                                <tr><th>Browser</th><td class="mono">Chromium {{ $summary['browser_version'] }}</td></tr>
                            @endif
                        </tbody>
                    </table>
                </div>
            </section>

            <section class="cc-card" aria-labelledby="hdr-wr-pages">
                <div class="cc-card-header">
                    <h2 class="cc-card-title" id="hdr-wr-pages">@include('sources._dashboard-icon', ['name' => 'development'])<span>Pages</span></h2>
                    <p class="cc-card-desc">Each configured page with its outcome and captured evidence.</p>
                </div>
                <div class="cc-card-body">
                    <table class="cc-table" data-test="website-run-pages">
                        <thead>
                            <tr><th>Development</th><th>Outcome</th><th>Checks</th><th>Evidence</th></tr>
                        </thead>
                        <tbody>
                            @foreach ($pages as $page)
                                @php $pageCaptures = $captures->get($page['key'] ?? '', collect()); @endphp
                                <tr>
                                    <td>
                                        {{ $page['label'] ?? $page['key'] }}
                                        <div class="cc-details muted mono">{{ $page['final_url'] ?? $page['url'] ?? '' }}</div>
                                    </td>
                                    <td>
                                        <span class="cc-badge {{ ($page['outcome'] ?? '') === 'ok' ? (empty($page['incomplete_reason']) ? 'cc-badge--ok' : 'cc-badge--warn') : 'cc-badge--fail' }}">{{ ($page['outcome'] ?? '') === 'ok' ? (empty($page['incomplete_reason']) ? 'Inspected' : 'Incomplete') : 'Failed' }}</span>
                                        @if (! empty($page['incomplete_reason']))
                                            <div class="cc-details muted">{{ Display::reason($page['incomplete_reason']) }}</div>
                                        @endif
                                        @if (! empty($page['failure_message']))
                                            <div class="cc-details muted">{{ $page['failure_message'] }}</div>
                                        @endif
                                    </td>
                                    <td class="mono">{{ (int) ($page['checks']['passed'] ?? 0) }} / {{ (int) ($page['checks']['failed'] ?? 0) }} / {{ (int) ($page['checks']['inconclusive'] ?? 0) }}<div class="cc-details muted">passed / failed / inconclusive</div></td>
                                    <td>
                                        @foreach ($pageCaptures as $capture)
                                            <a href="{{ route('website-integrity.captures.show', $capture) }}">Attempt {{ $capture->attempt }}</a>@if (! $loop->last) <span class="muted">|</span> @endif
                                        @endforeach
                                        @if ($pageCaptures->isEmpty())
                                            <span class="muted">Removed by retention</span>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </section>

            @if ($reasons !== [])
                <section class="cc-card" aria-labelledby="hdr-wr-reasons">
                    <div class="cc-card-header">
                        <h2 class="cc-card-title" id="hdr-wr-reasons">@include('sources._dashboard-icon', ['name' => 'info'])<span>Why some checks were inconclusive</span></h2>
                        <p class="cc-card-desc">Inconclusive checks are not treated as passes or failures.</p>
                    </div>
                    <div class="cc-card-body">
                        <table class="cc-kv">
                            <tbody>
                                @foreach ($reasons as $reason => $count)
                                    <tr><th>{{ Display::reason((string) $reason) }}</th><td class="mono">{{ (int) $count }}</td></tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </section>
            @endif

            @if ($transitions->isNotEmpty())
                <section class="cc-card" aria-labelledby="hdr-wr-transitions">
                    <div class="cc-card-header">
                        <h2 class="cc-card-title" id="hdr-wr-transitions">@include('sources._dashboard-icon', ['name' => 'change'])<span>Finding changes in this inspection</span></h2>
                    </div>
                    <div class="cc-card-body">
                        <table class="cc-table">
                            <thead><tr><th>Finding</th><th>Change</th><th>Observed / expected</th></tr></thead>
                            <tbody>
                                @foreach ($transitions as $observation)
                                    <tr>
                                        <td>@if ($observation->finding)<a href="{{ route('website-integrity.findings.show', $observation->finding) }}">{{ $observation->finding->entity_label }}: {{ Display::rule($observation->finding->rule) }}</a>@endif</td>
                                        <td>{{ Display::transition($observation->transition) }}</td>
                                        <td class="mono">{{ $observation->observed_value ?? '-' }} <span class="muted">/ {{ $observation->expected_value ?? '-' }}</span></td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </section>
            @endif
        </div>
    </body>
</html>
