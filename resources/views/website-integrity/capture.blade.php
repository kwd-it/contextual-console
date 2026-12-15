<!doctype html>
<html lang="en">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <title>Contextual Console - Page capture #{{ $capture->id }}</title>
        @include('sources._dashboard-styles')
    </head>
    <body>
        @php
            use App\Support\WebsiteIntegrityDisplay as Display;
            use App\Support\DisplayTimestamp;

            $evidence = is_array($capture->evidence) ? $capture->evidence : [];
            $blocks = is_array($evidence['jsonld'] ?? null) ? $evidence['jsonld'] : [];
            $rendered = is_array($evidence['rendered'] ?? null) ? $evidence['rendered'] : [];
            $original = is_array($evidence['original'] ?? null) ? $evidence['original'] : [];
            $blocked = is_array($evidence['blocked'] ?? null) ? $evidence['blocked'] : [];
            $pretty = function (?string $text): string {
                $decoded = $text !== null ? json_decode($text, true) : null;

                return is_array($decoded) ? (string) json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : (string) $text;
            };
        @endphp
        <div class="cc-page">
            @include('sources._dashboard-nav')

            <div class="muted cc-back">
                @if ($capture->run)
                    <a href="{{ route('website-integrity.runs.show', $capture->run) }}">Back to inspection #{{ $capture->run->id }}</a>
                @endif
            </div>

            <header class="cc-page-header">
                <h1 class="cc-page-title">@include('sources._dashboard-icon', ['name' => 'website'])<span>Page capture: {{ $capture->page_key }} (attempt {{ $capture->attempt }})</span></h1>
                <p class="cc-page-sub">Evidence kept for investigation. Full page HTML is not stored; hashes identify the documents.</p>
            </header>

            <section class="cc-card" aria-labelledby="hdr-wc-summary">
                <div class="cc-card-header">
                    <h2 class="cc-card-title" id="hdr-wc-summary">@include('sources._dashboard-icon', ['name' => 'info'])<span>Capture</span></h2>
                </div>
                <div class="cc-card-body">
                    <table class="cc-kv">
                        <tbody>
                            <tr><th>Outcome</th><td>{{ ucfirst($capture->outcome) }}@if ($capture->failure_type) <span class="muted">({{ $capture->failure_type }}: {{ $capture->failure_message }})</span>@endif</td></tr>
                            <tr><th>Captured</th><td class="mono cc-time">{{ DisplayTimestamp::format($capture->captured_at) }}</td></tr>
                            <tr><th>URL</th><td class="mono">{{ $capture->url }}</td></tr>
                            @if ($capture->final_url && $capture->final_url !== $capture->url)
                                <tr><th>Final URL</th><td class="mono">{{ $capture->final_url }}</td></tr>
                            @endif
                            <tr><th>HTTP status</th><td class="mono">{{ $capture->http_status ?? '-' }}</td></tr>
                            <tr><th>Settled</th><td>{{ $capture->settled ? 'Yes' : 'No' }}@if (! empty($evidence['incomplete_reason'])) <span class="muted">({{ Display::reason($evidence['incomplete_reason']) }})</span>@endif</td></tr>
                            <tr><th>Structured data blocks</th><td class="mono">{{ $capture->jsonld_rendered_count }} rendered: {{ $capture->jsonld_server_count }} from server HTML, {{ $capture->jsonld_injected_count }} added by script, {{ $capture->jsonld_modified_count }} changed by script, {{ $capture->jsonld_invalid_count }} invalid{{ (int) ($evidence['removed_server_blocks'] ?? 0) > 0 ? ', '.(int) $evidence['removed_server_blocks'].' removed by script' : '' }}</td></tr>
                            <tr><th>Server HTML</th><td class="mono">{{ $original['bytes'] ?? '-' }} bytes @if (! empty($original['sha256']))<span class="muted">sha256 {{ substr($original['sha256'], 0, 16) }}</span>@endif @if (! empty($original['too_large']))<span class="muted">(too large to analyse)</span>@endif</td></tr>
                            <tr><th>Rendered HTML</th><td class="mono">{{ $rendered['bytes'] ?? '-' }} bytes @if (! empty($rendered['sha256']))<span class="muted">sha256 {{ substr($rendered['sha256'], 0, 16) }}</span>@endif</td></tr>
                            @if (! empty($rendered['meta']['title']))
                                <tr><th>Title</th><td>{{ $rendered['meta']['title'] }}</td></tr>
                            @endif
                            @foreach ((array) ($evidence['redirects'] ?? []) as $redirect)
                                <tr><th>Redirect</th><td class="mono">{{ $redirect['status'] ?? '' }} {{ $redirect['from'] ?? '' }} to {{ $redirect['to'] ?? '' }}</td></tr>
                            @endforeach
                            @foreach ((array) ($evidence['required_scripts'] ?? []) as $script)
                                <tr><th>Required script</th><td class="mono">{{ $script['prefix'] ?? '' }}: {{ ($script['loaded'] ?? false) ? 'loaded' : 'not loaded' }}</td></tr>
                            @endforeach
                            <tr>
                                <th>Requests refused</th>
                                <td class="mono">
                                    {{ (int) ($blocked['count'] ?? 0) }}
                                    @if (! empty($blocked['by_reason']))
                                        <div class="cc-details muted">@foreach ($blocked['by_reason'] as $reason => $count){{ $reason }}: {{ $count }}@if (! $loop->last), @endif @endforeach</div>
                                    @endif
                                </td>
                            </tr>
                            @if (! empty($evidence['timings']))
                                <tr><th>Timings</th><td class="mono">@foreach ($evidence['timings'] as $name => $ms){{ str_replace('_ms', '', $name) }} {{ $ms }} ms{{ $loop->last ? '' : ', ' }}@endforeach</td></tr>
                            @endif
                        </tbody>
                    </table>
                </div>
            </section>

            @foreach (['rendered' => 'Visible values on the rendered page', 'original' => 'Values in the server HTML'] as $which => $title)
                @php $extracts = is_array(($which === 'rendered' ? $rendered : $original)['extracts'] ?? null) ? ($which === 'rendered' ? $rendered : $original)['extracts'] : []; @endphp
                @if ($extracts !== [])
                    <section class="cc-card" aria-labelledby="hdr-wc-{{ $which }}">
                        <div class="cc-card-header">
                            <h2 class="cc-card-title" id="hdr-wc-{{ $which }}">@include('sources._dashboard-icon', ['name' => 'info'])<span>{{ $title }}</span></h2>
                        </div>
                        <div class="cc-card-body">
                            <table class="cc-kv">
                                <tbody>
                                    @foreach ($extracts as $name => $extract)
                                        <tr>
                                            <th>{{ str_replace('_', ' ', $name) }}</th>
                                            <td>
                                                <span class="mono muted">{{ $extract['selector'] ?? '' }} ({{ (int) ($extract['total'] ?? 0) }} match(es){{ ! empty($extract['invalid']) ? ', invalid selector' : '' }})</span>
                                                @foreach ((array) ($extract['matches'] ?? []) as $match)
                                                    <div class="cc-details">"{{ $match['text'] ?? '' }}"@if (($match['visible'] ?? null) === false) <span class="muted">(hidden)</span>@endif</div>
                                                @endforeach
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    </section>
                @endif
            @endforeach

            <section class="cc-card" aria-labelledby="hdr-wc-jsonld">
                <div class="cc-card-header">
                    <h2 class="cc-card-title" id="hdr-wc-jsonld">@include('sources._dashboard-icon', ['name' => 'info'])<span>Structured data on the rendered page</span></h2>
                    <p class="cc-card-desc">Every JSON-LD block after scripts ran, with where it came from.</p>
                </div>
                <div class="cc-card-body cc-card-body--padded">
                    @if ($blocks === [])
                        <p class="muted cc-empty">No JSON-LD blocks were found on the rendered page.</p>
                    @endif
                    @foreach ($blocks as $block)
                        <div class="cc-details" data-test="website-capture-block" style="{{ $loop->first ? '' : 'margin-top:18px;' }}">
                            <strong>Block {{ (int) ($block['index'] ?? 0) + 1 }}</strong>
                            <span class="cc-badge {{ ($block['origin'] ?? '') === 'server' ? 'cc-badge--neutral' : 'cc-badge--info' }}">{{ Display::blockOrigin($block['origin'] ?? null) }}</span>
                            @if (! ($block['valid'] ?? true))
                                <span class="cc-badge cc-badge--warn">{{ $block['error'] ?? 'Invalid' }}</span>
                            @endif
                            <span class="muted mono">{{ (int) ($block['bytes'] ?? 0) }} bytes</span>
                        </div>
                        @if (($block['text'] ?? null) !== null)
                            <pre class="mono" style="white-space:pre-wrap; word-break:break-word; margin:8px 0 0; padding:12px 14px; overflow-x:auto; font-size:0.8125rem; background:var(--cc-surface-muted); border:1px solid var(--cc-border); border-radius:var(--cc-radius-sm);">{{ $pretty($block['text']) }}</pre>
                        @endif
                    @endforeach
                </div>
            </section>
        </div>
    </body>
</html>
