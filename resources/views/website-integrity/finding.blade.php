<!doctype html>
<html lang="en">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <title>Contextual Console - Website finding #{{ $finding->id }}</title>
        @include('sources._dashboard-styles')
    </head>
    <body>
        @php
            use App\Support\WebsiteIntegrityDisplay as Display;
            use App\Support\DisplayTimestamp;
            use App\Core\Models\WebsiteFinding;

            $source = $finding->monitoredSource;
            $evidence = is_array($finding->context['evidence'] ?? null) ? $finding->context['evidence'] : [];
            $structured = is_array($evidence['structured'] ?? null) ? $evidence['structured'] : [];
            $visible = is_array($evidence['visible'] ?? null) ? $evidence['visible'] : null;
            $calculated = is_array($evidence['calculated'] ?? null) ? $evidence['calculated'] : null;
        @endphp
        <div class="cc-page">
            @include('sources._dashboard-nav')

            <div class="muted cc-back">
                <a href="{{ route('website-integrity.index', ['source' => $finding->monitored_source_id]) }}">Back to website integrity</a>
            </div>

            <header class="cc-page-header">
                <h1 class="cc-page-title" data-test="website-finding-title">@include('sources._dashboard-icon', ['name' => 'website'])<span>{{ $finding->entity_label }}: {{ Display::rule($finding->rule) }}</span></h1>
                <p class="cc-page-sub">{{ $finding->message }}</p>
            </header>

            @if (session('status'))
                <p class="cc-flash" role="status">{{ session('status') }}</p>
            @endif

            <section class="cc-card" aria-labelledby="hdr-wf-summary">
                <div class="cc-card-header">
                    <h2 class="cc-card-title" id="hdr-wf-summary">@include('sources._dashboard-icon', ['name' => 'issue'])<span>Summary</span></h2>
                    <p class="cc-card-desc">What was compared, where each value came from, and the finding's state.</p>
                </div>
                <div class="cc-card-body">
                    <table class="cc-kv">
                        <tbody>
                            <tr><th>Severity</th><td>@include('sources._dashboard-severity-badge', ['severity' => $finding->severity, 'label' => $finding->severity])</td></tr>
                            <tr>
                                <th>State</th>
                                <td>
                                    <span class="cc-badge {{ Display::stateBadge($finding->state) }}" data-test="website-finding-state">{{ $finding->stateLabel() }}</span>
                                    @if ($finding->state === WebsiteFinding::STATE_UNVERIFIED)
                                        <div class="cc-details muted">Seen {{ (int) $finding->failure_streak }} time(s); reported once confirmed by a further observation.</div>
                                    @endif
                                </td>
                            </tr>
                            <tr><th>Review</th><td>{{ ucfirst($finding->review_status) }}@if ($finding->reviewedBy) <span class="muted">by {{ $finding->reviewedBy->name }}, {{ DisplayTimestamp::format($finding->reviewed_at) }}</span>@endif</td></tr>
                            @if ($finding->excepted)
                                <tr><th>Intentional exception</th><td data-test="website-finding-exception">{{ $finding->exception_reason }}</td></tr>
                            @endif
                            <tr><th>Site</th><td>{{ $source?->display_label }} <span class="muted mono">{{ $source?->key }}</span></td></tr>
                            <tr><th>Development</th><td>{{ $finding->entity_label }} <span class="muted mono">{{ $finding->entity_key }}</span></td></tr>
                            <tr><th>Check</th><td>{{ Display::rule($finding->rule) }} <span class="muted mono">{{ $finding->rule }}{{ $finding->field ? ' / '.$finding->field : '' }}</span></td></tr>
                            <tr><th>Observed</th><td><span class="mono" data-test="website-finding-observed">{{ $finding->observed_value ?? '-' }}</span><div class="cc-details muted">{{ Display::origin($finding->observed_origin) }}</div></td></tr>
                            <tr><th>Expected</th><td><span class="mono" data-test="website-finding-expected">{{ $finding->expected_value ?? '-' }}</span><div class="cc-details muted">{{ Display::origin($finding->expected_origin) }}</div></td></tr>
                            <tr><th>Page</th><td class="mono">{{ $finding->page_url ?? '-' }}</td></tr>
                            <tr><th>First detected</th><td class="mono cc-time">{{ DisplayTimestamp::format($finding->first_detected_at) }}@if ($finding->is_baseline) <span class="muted">(present when this check was first evaluated)</span>@endif</td></tr>
                            <tr><th>Last detected</th><td class="mono cc-time">{{ DisplayTimestamp::format($finding->last_detected_at) }}</td></tr>
                            <tr><th>Last evaluated</th><td class="mono cc-time">{{ DisplayTimestamp::format($finding->last_evaluated_at) }}</td></tr>
                            @if ($finding->confirmed_at)
                                <tr><th>Confirmed</th><td class="mono cc-time">{{ DisplayTimestamp::format($finding->confirmed_at) }}</td></tr>
                            @endif
                            @if ($finding->resolved_at)
                                <tr><th>Recovery verified</th><td class="mono cc-time">{{ DisplayTimestamp::format($finding->resolved_at) }}</td></tr>
                            @endif
                            @if ((int) $finding->change_count > 0 || (int) $finding->recurrence_count > 0)
                                <tr><th>History</th><td>{{ (int) $finding->change_count }} material change(s), {{ (int) $finding->recurrence_count }} recurrence(s)</td></tr>
                            @endif
                            @if ($finding->lastCapture)
                                <tr><th>Evidence</th><td><a href="{{ route('website-integrity.captures.show', $finding->lastCapture) }}">Latest page capture</a>@if ($finding->lastRun) <span class="muted">|</span> <a href="{{ route('website-integrity.runs.show', $finding->lastRun) }}">Inspection #{{ $finding->lastRun->id }}</a>@endif</td></tr>
                            @endif
                        </tbody>
                    </table>
                </div>
            </section>

            @if ($structured !== [] || $visible !== null || $calculated !== null)
                <section class="cc-card" aria-labelledby="hdr-wf-evidence">
                    <div class="cc-card-header">
                        <h2 class="cc-card-title" id="hdr-wf-evidence">@include('sources._dashboard-icon', ['name' => 'info'])<span>Evidence at last detection</span></h2>
                        <p class="cc-card-desc">Values read from the development's own structured data entity, the visible page and WordPress plot data.</p>
                    </div>
                    <div class="cc-card-body">
                        <table class="cc-kv">
                            <tbody>
                                @foreach ($structured as $item)
                                    @if (is_array($item))
                                        <tr>
                                            <th>Structured data</th>
                                            <td class="mono">{{ $item['value'] ?? ($item['raw'] ?? '-') }} <span class="muted">{{ Display::blockOrigin($item['origin'] ?? null) }}{{ isset($item['basis']) ? ', '.str_replace('_', ' ', $item['basis']) : '' }}{{ isset($item['path']) ? ', '.$item['path'] : '' }}</span></td>
                                        </tr>
                                    @elseif (is_string($item))
                                        <tr><th>Structured data</th><td class="mono">{{ $item }}</td></tr>
                                    @endif
                                @endforeach
                                @if ($visible !== null)
                                    <tr>
                                        <th>Visible text</th>
                                        <td>
                                            <span class="mono">{{ $visible['selector'] ?? '' }}</span>
                                            @foreach ((array) ($visible['texts'] ?? []) as $text)
                                                <div class="cc-details">"{{ $text }}"</div>
                                            @endforeach
                                            @if (array_key_exists('in_server_html', $visible))
                                                <div class="cc-details muted">{{ $visible['in_server_html'] ? 'Also present in the server HTML.' : 'Not present in the server HTML (rendered by a script).' }}</div>
                                            @endif
                                        </td>
                                    </tr>
                                @endif
                                @if ($calculated !== null)
                                    <tr>
                                        <th>WordPress plot data</th>
                                        <td>
                                            @if (($calculated['outcome'] ?? null) === 'price')
                                                <span class="mono">GBP {{ number_format(((int) $calculated['pence']) / 100) }}</span>
                                                <span class="muted">lowest of {{ (int) ($calculated['eligible'] ?? 0) }} available plot(s) out of {{ (int) ($calculated['plots'] ?? 0) }} published</span>
                                            @elseif (($calculated['outcome'] ?? null) === 'no_eligible_plots')
                                                No available plots among {{ (int) ($calculated['plots'] ?? 0) }} published plot(s).
                                            @else
                                                <span class="muted">{{ Display::reason($calculated['reason'] ?? null) }}</span>
                                            @endif
                                            @if (! empty($evidence['plot_snapshot_captured_at']))
                                                <div class="cc-details muted">Snapshot captured {{ DisplayTimestamp::format(\Illuminate\Support\Carbon::parse($evidence['plot_snapshot_captured_at'])) }}</div>
                                            @endif
                                        </td>
                                    </tr>
                                @endif
                            </tbody>
                        </table>
                    </div>
                </section>
            @endif

            <section class="cc-card" aria-labelledby="hdr-wf-review">
                <div class="cc-card-header">
                    <h2 class="cc-card-title" id="hdr-wf-review">@include('sources._dashboard-icon', ['name' => 'issue'])<span>Review</span></h2>
                    <p class="cc-card-desc">Acknowledged findings stay visible as information; suppressed findings are hidden from reports. Both reopen automatically if the finding materially changes or recurs. For an intended, lasting difference, add an exception with a reason to the monitor configuration.</p>
                </div>
                <form class="cc-issue-review-form" method="post" action="{{ route('website-integrity.findings.update', $finding) }}" aria-label="Review finding" data-test="website-finding-review-form">
                    @csrf
                    @method('PATCH')
                    <div class="cc-card-body">
                        <table class="cc-kv">
                            <tbody>
                                <tr>
                                    <th scope="row"><label for="wf-review-status">Review status</label></th>
                                    <td>
                                        <div class="cc-issue-review-form__controls">
                                            <select id="wf-review-status" name="review_status">
                                                @foreach (WebsiteFinding::REVIEW_STATUSES as $opt)
                                                    <option value="{{ $opt }}" @selected($finding->review_status === $opt)>{{ ucfirst($opt) }}</option>
                                                @endforeach
                                            </select>
                                        </div>
                                    </td>
                                </tr>
                                <tr>
                                    <th scope="row"><label for="wf-review-note">Note</label></th>
                                    <td><textarea id="wf-review-note" name="review_note" rows="3" maxlength="2000" style="width:100%; box-sizing:border-box; padding:7px 10px; font:inherit; font-size:0.8125rem; color:var(--cc-text); background:var(--cc-surface); border:1px solid var(--cc-border-strong); border-radius:var(--cc-radius-sm);">{{ $finding->review_note }}</textarea></td>
                                </tr>
                                <tr><th></th><td><div class="cc-issue-review-form__controls"><button type="submit">Save review</button></div></td></tr>
                            </tbody>
                        </table>
                    </div>
                </form>
            </section>

            <section class="cc-card" aria-labelledby="hdr-wf-history">
                <div class="cc-card-header">
                    <h2 class="cc-card-title" id="hdr-wf-history">@include('sources._dashboard-icon', ['name' => 'run'])<span>Observation history</span></h2>
                    <p class="cc-card-desc">Each evaluation of this finding, newest first. Inconclusive observations never change the state.</p>
                </div>
                <div class="cc-card-body">
                    @if ($observations->isEmpty())
                        <p class="muted cc-empty">No observations recorded.</p>
                    @else
                        <table class="cc-table" data-test="website-finding-history">
                            <thead>
                                <tr><th>When</th><th>Outcome</th><th>Observed / expected</th><th>State change</th><th>Inspection</th></tr>
                            </thead>
                            <tbody>
                                @foreach ($observations as $observation)
                                    <tr>
                                        <td class="mono cc-time">{{ DisplayTimestamp::format($observation->observed_at) }}</td>
                                        <td>
                                            {{ ucfirst($observation->outcome) }}
                                            @if ($observation->reason)
                                                <div class="cc-details muted">{{ Display::reason($observation->reason) }}</div>
                                            @endif
                                        </td>
                                        <td class="mono">{{ $observation->observed_value ?? '-' }} <span class="muted">/ {{ $observation->expected_value ?? '-' }}</span></td>
                                        <td>{{ Display::transition($observation->transition) }}</td>
                                        <td class="mono"><a href="{{ route('website-integrity.runs.show', $observation->website_inspection_run_id) }}">#{{ $observation->website_inspection_run_id }}</a></td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    @endif
                </div>
            </section>
        </div>
    </body>
</html>
