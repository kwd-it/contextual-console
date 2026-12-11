@php
    use App\Support\DailyMonitoringSummaryReport as Report;
    use App\Support\DailyMonitoringSummarySourceSection as Section;
    use App\Support\DailyMonitoringSummaryText as Text;

    // Colour tokens per severity. Symbols are HTML entities so the template stays plain ASCII;
    // every symbol is paired with a text label, so meaning never depends on colour or glyph alone.
    $tones = [
        Report::SEVERITY_ERROR => ['solid' => '#c81e1e', 'tint' => '#2a1216', 'line' => '#7f1d1d', 'text' => '#fca5a5', 'on' => '#ffffff', 'glyph' => '&#10005;'],
        Report::SEVERITY_WARNING => ['solid' => '#f59e0b', 'tint' => '#2a2010', 'line' => '#78530b', 'text' => '#fcd34d', 'on' => '#1c1405', 'glyph' => '!'],
        Report::SEVERITY_INFO => ['solid' => '#2563eb', 'tint' => '#14233f', 'line' => '#1e3a6e', 'text' => '#93c5fd', 'on' => '#ffffff', 'glyph' => 'i'],
        Report::SEVERITY_CHANGES => ['solid' => '#2563eb', 'tint' => '#14233f', 'line' => '#1e3a6e', 'text' => '#93c5fd', 'on' => '#ffffff', 'glyph' => '&#916;'],
        Report::SEVERITY_CLEAR => ['solid' => '#15803d', 'tint' => '#0f2a1b', 'line' => '#14532d', 'text' => '#86efac', 'on' => '#ffffff', 'glyph' => '&#10003;'],
    ];

    $overall = $report->overallSeverity();
    $banner = $tones[$overall];
    $bannerSolid = in_array($overall, [Report::SEVERITY_ERROR, Report::SEVERITY_WARNING, Report::SEVERITY_CLEAR], true);
    $bannerBg = $bannerSolid ? $banner['solid'] : $banner['tint'];
    $bannerText = $bannerSolid ? $banner['on'] : '#e8edf6';
    $bannerSubText = match ($overall) {
        Report::SEVERITY_ERROR => '#fee2e2',
        Report::SEVERITY_WARNING => '#3b2a06',
        Report::SEVERITY_CLEAR => '#dcfce7',
        default => '#bfd3f5',
    };
    $bannerGlyphBg = match ($overall) {
        Report::SEVERITY_ERROR, Report::SEVERITY_CLEAR => '#ffffff',
        Report::SEVERITY_WARNING => '#1c1405',
        default => $banner['solid'],
    };
    $bannerGlyphColor = match ($overall) {
        Report::SEVERITY_ERROR, Report::SEVERITY_CLEAR => $banner['solid'],
        Report::SEVERITY_WARNING => '#f59e0b',
        default => '#ffffff',
    };

    $font = "-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif";
    $mono = "SFMono-Regular,Consolas,'Liberation Mono',Menlo,monospace";
    $link = 'color:#93c5fd;text-decoration:underline;';

    $attention = $report->sourcesWithSeverity(Report::SEVERITY_ERROR);
    $warnings = $report->sourcesWithWarnings();
    $routine = $report->sourcesWithRoutineActivity();
@endphp
<!DOCTYPE html>
<html lang="en" xmlns="http://www.w3.org/1999/xhtml" xmlns:v="urn:schemas-microsoft-com:vml" xmlns:o="urn:schemas-microsoft-com:office:office">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <meta name="x-apple-disable-message-reformatting">
    <meta name="color-scheme" content="dark light">
    <meta name="supported-color-schemes" content="dark light">
    <title>{{ $report->title }}</title>
    <!--[if mso]>
    <noscript><xml><o:OfficeDocumentSettings><o:PixelsPerInch>96</o:PixelsPerInch></o:OfficeDocumentSettings></xml></noscript>
    <style>table, td, th, p, a, span { font-family: Arial, Helvetica, sans-serif !important; }</style>
    <![endif]-->
    <style>
        :root { color-scheme: dark light; supported-color-schemes: dark light; }
        body { margin: 0 !important; padding: 0 !important; width: 100% !important; }
        a { color: #93c5fd; }
        @media only screen and (max-width: 520px) {
            .cc-outer { padding: 8px 4px !important; }
            .cc-pad { padding-left: 12px !important; padding-right: 12px !important; }
            .cc-headline { font-size: 18px !important; }
            .cc-num { width: 38px !important; padding-left: 2px !important; padding-right: 2px !important; }
            .cc-th { font-size: 9px !important; letter-spacing: 0 !important; }
            .cc-hide-sm { display: none !important; }
        }
    </style>
</head>
<body style="margin:0;padding:0;background-color:#0a0f1c;color:#e8edf6;font-family:{!! $font !!};-webkit-text-size-adjust:100%;-ms-text-size-adjust:100%;">
<div style="display:none;font-size:1px;line-height:1px;max-height:0;max-width:0;opacity:0;overflow:hidden;mso-hide:all;color:#0a0f1c;">{{ $report->preheader() }}@for ($i = 0; $i < 60; $i++)&#847;&zwnj;&nbsp;@endfor</div>
<table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%" bgcolor="#0a0f1c" style="background-color:#0a0f1c;">
    <tr>
        <td class="cc-outer" align="center" style="padding:16px 10px;">
            <!--[if mso]><table role="presentation" cellpadding="0" cellspacing="0" border="0" width="640"><tr><td><![endif]-->
            <table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%" style="max-width:640px;width:100%;">

                {{-- Header --}}
                <tr>
                    <td class="cc-pad" style="padding:0 4px 10px 4px;">
                        <table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%">
                            <tr>
                                <td style="font-family:{!! $font !!};font-size:12px;line-height:16px;color:#8b98b0;">
                                    <span style="font-weight:bold;letter-spacing:1px;color:#c7d2e3;">CONTEXTUAL CONSOLE</span>
                                    <span class="cc-hide-sm"><span style="color:#4b5870;">&nbsp;|&nbsp;</span>{{ $report->title }}</span>
                                </td>
                                @if ($report->reportDateLabel !== null)
                                    <td align="right" style="font-family:{!! $font !!};font-size:12px;line-height:16px;color:#8b98b0;white-space:nowrap;">{{ $report->reportDateLabel }}</td>
                                @endif
                            </tr>
                        </table>
                    </td>
                </tr>

                {{-- Overall status banner --}}
                <tr>
                    <td style="padding:0;">
                        <table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%" bgcolor="{{ $bannerBg }}" style="background-color:{{ $bannerBg }};border-radius:8px;@if (! $bannerSolid) border-left:4px solid {{ $banner['solid'] }}; @endif">
                            <tr>
                                <td width="44" valign="middle" style="padding:14px 0 14px 16px;width:44px;">
                                    <table role="presentation" cellpadding="0" cellspacing="0" border="0">
                                        <tr>
                                            <td align="center" valign="middle" width="36" height="36" bgcolor="{{ $bannerGlyphBg }}" style="width:36px;height:36px;border-radius:18px;background-color:{{ $bannerGlyphBg }};color:{{ $bannerGlyphColor }};font-family:Arial,Helvetica,sans-serif;font-size:20px;line-height:36px;font-weight:bold;" aria-hidden="true">{!! $banner['glyph'] !!}</td>
                                        </tr>
                                    </table>
                                </td>
                                <td valign="middle" style="padding:14px 16px 14px 12px;">
                                    <p class="cc-headline" style="margin:0;font-family:{!! $font !!};font-size:20px;line-height:26px;font-weight:bold;color:{{ $bannerText }};">{{ $report->headline() }}</p>
                                    <p style="margin:2px 0 0 0;font-family:{!! $font !!};font-size:13px;line-height:18px;color:{{ $bannerSubText }};">{{ $report->bannerDetail() }}</p>
                                </td>
                            </tr>
                        </table>
                    </td>
                </tr>

                @if ($report->hasSources())
                    {{-- Site comparison --}}
                    <tr>
                        <td style="padding:14px 0 0 0;">
                            <table cellpadding="0" cellspacing="0" border="0" width="100%" bgcolor="#121a2c" style="background-color:#121a2c;border:1px solid #233049;border-radius:8px;border-collapse:separate;">
                                <tr>
                                    <th scope="col" colspan="2" align="left" class="cc-th cc-pad" style="padding:9px 8px 7px 14px;font-family:{!! $font !!};font-size:10px;line-height:12px;font-weight:bold;letter-spacing:1px;text-transform:uppercase;color:#8b98b0;border-bottom:1px solid #233049;">Site</th>
                                    <th scope="col" align="center" class="cc-th cc-num" width="62" style="width:62px;padding:9px 4px 7px 4px;font-family:{!! $font !!};font-size:10px;line-height:12px;font-weight:bold;letter-spacing:1px;text-transform:uppercase;color:#8b98b0;border-bottom:1px solid #233049;">Errors</th>
                                    <th scope="col" align="center" class="cc-th cc-num" width="62" style="width:62px;padding:9px 4px 7px 4px;font-family:{!! $font !!};font-size:10px;line-height:12px;font-weight:bold;letter-spacing:1px;text-transform:uppercase;color:#8b98b0;border-bottom:1px solid #233049;">Warnings</th>
                                    <th scope="col" align="center" class="cc-th cc-num" width="62" style="width:62px;padding:9px 4px 7px 4px;font-family:{!! $font !!};font-size:10px;line-height:12px;font-weight:bold;letter-spacing:1px;text-transform:uppercase;color:#8b98b0;border-bottom:1px solid #233049;">Info</th>
                                    <th scope="col" align="center" class="cc-th cc-num" width="62" style="width:62px;padding:9px 10px 7px 4px;font-family:{!! $font !!};font-size:10px;line-height:12px;font-weight:bold;letter-spacing:1px;text-transform:uppercase;color:#8b98b0;border-bottom:1px solid #233049;">Changes</th>
                                </tr>
                                @foreach ($report->sources as $source)
                                    @php
                                        $tone = $tones[$source->severity()];
                                        $isError = $source->severity() === Report::SEVERITY_ERROR;
                                        $rowBg = $isError ? $tone['tint'] : '#121a2c';
                                        $rowBorder = $loop->first ? '' : 'border-top:1px solid #233049;';
                                        $counts = [
                                            ['value' => $source->errorFindingCount(), 'color' => '#f87171'],
                                            ['value' => $source->warningFindingCount(), 'color' => '#fbbf24'],
                                            ['value' => $source->infoCount, 'color' => '#93c5fd'],
                                            ['value' => $source->changeCount(), 'color' => '#dbe4f0'],
                                        ];
                                    @endphp
                                    <tr>
                                        <td width="34" valign="middle" bgcolor="{{ $rowBg }}" class="cc-pad" style="width:34px;padding:9px 0 9px 14px;background-color:{{ $rowBg }};{{ $rowBorder }}">
                                            <table role="presentation" cellpadding="0" cellspacing="0" border="0">
                                                <tr>
                                                    <td align="center" valign="middle" width="22" height="22" bgcolor="{{ $tone['solid'] }}" style="width:22px;height:22px;border-radius:11px;background-color:{{ $tone['solid'] }};color:{{ $tone['on'] }};font-family:Arial,Helvetica,sans-serif;font-size:12px;line-height:22px;font-weight:bold;" aria-hidden="true">{!! $tone['glyph'] !!}</td>
                                                </tr>
                                            </table>
                                        </td>
                                        <td valign="middle" bgcolor="{{ $rowBg }}" style="padding:8px 6px 8px 10px;background-color:{{ $rowBg }};{{ $rowBorder }}">
                                            <p style="margin:0;font-family:{!! $font !!};font-size:14px;line-height:18px;font-weight:bold;color:#f1f5f9;">
                                                @if ($source->sourceShowUrl !== null)
                                                    <a href="{{ $source->sourceShowUrl }}" style="color:#f1f5f9;text-decoration:none;">{{ $source->name }}</a>
                                                @else
                                                    {{ $source->name }}
                                                @endif
                                            </p>
                                            <p style="margin:1px 0 0 0;font-family:{!! $font !!};font-size:11px;line-height:14px;font-weight:bold;letter-spacing:0.5px;text-transform:uppercase;color:{{ $tone['text'] }};">{{ $source->statusLabel() }}</p>
                                        </td>
                                        @foreach ($counts as $count)
                                            <td align="center" valign="middle" class="cc-num" width="62" bgcolor="{{ $rowBg }}" style="width:62px;padding:8px 4px;{{ $loop->last ? 'padding-right:10px;' : '' }}background-color:{{ $rowBg }};{{ $rowBorder }}font-family:{!! $font !!};font-size:15px;line-height:18px;@if ($count['value'] > 0) font-weight:bold;color:{{ $count['color'] }}; @else color:#4f5d77; @endif">{{ $count['value'] }}</td>
                                        @endforeach
                                    </tr>
                                @endforeach
                            </table>
                        </td>
                    </tr>

                    {{-- Errors: current failures, missing runs and error findings --}}
                    @if ($attention !== [])
                        <tr>
                            <td style="padding:18px 2px 6px 2px;font-family:{!! $font !!};font-size:11px;line-height:14px;font-weight:bold;letter-spacing:1px;text-transform:uppercase;color:#f87171;">
                                <span aria-hidden="true">{!! $tones[Report::SEVERITY_ERROR]['glyph'] !!}&nbsp;</span>Needs attention
                            </td>
                        </tr>
                        @foreach ($attention as $source)
                            @php $tone = $tones[Report::SEVERITY_ERROR]; @endphp
                            <tr>
                                <td style="padding:0 0 8px 0;">
                                    <table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%" bgcolor="{{ $tone['tint'] }}" style="background-color:{{ $tone['tint'] }};border:1px solid {{ $tone['line'] }};border-left:4px solid {{ $tone['solid'] }};border-radius:6px;">
                                        <tr>
                                            <td class="cc-pad" style="padding:11px 14px 12px 14px;">
                                                <table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%">
                                                    <tr>
                                                        <td valign="top" style="font-family:{!! $font !!};font-size:15px;line-height:20px;font-weight:bold;color:#ffffff;">
                                                            @if ($source->sourceShowUrl !== null)
                                                                <a href="{{ $source->sourceShowUrl }}" style="color:#ffffff;text-decoration:none;">{{ $source->name }}</a>
                                                            @else
                                                                {{ $source->name }}
                                                            @endif
                                                        </td>
                                                        <td valign="top" align="right" style="padding-left:8px;white-space:nowrap;">
                                                            <span style="display:inline-block;padding:2px 8px;border-radius:10px;background-color:{{ $tone['solid'] }};color:#ffffff;font-family:{!! $font !!};font-size:11px;line-height:16px;font-weight:bold;letter-spacing:0.5px;text-transform:uppercase;">{{ $source->statusLabel() }}</span>
                                                        </td>
                                                    </tr>
                                                </table>
                                                @if (in_array($source->status, [Section::STATUS_FAILING, Section::STATUS_MISSING], true))
                                                    <p style="margin:4px 0 0 0;font-family:{!! $font !!};font-size:13px;line-height:18px;color:#fecaca;">{{ $source->statusDetail }}</p>
                                                @endif
                                                @if ($source->failureReason !== null)
                                                    <p style="margin:8px 0 0 0;padding:7px 10px;background-color:#1a0b0e;border:1px solid {{ $tone['line'] }};border-radius:4px;font-family:{!! $mono !!};font-size:12px;line-height:17px;color:#fecaca;word-break:break-word;">{{ $source->failureReason }}</p>
                                                @endif
                                                @foreach ($source->groupsWithSeverity(Report::SEVERITY_ERROR) as $group)
                                                    <p style="margin:8px 0 0 0;font-family:{!! $font !!};font-size:13px;line-height:18px;color:#f1f5f9;">
                                                        <span style="color:#f87171;font-weight:bold;" aria-hidden="true">{!! $tone['glyph'] !!}&nbsp;</span><strong>{{ $group->message }}</strong>
                                                        <span style="color:#fca5a5;">&nbsp;{{ Text::plural($group->count, 'issue') }}</span>
                                                    </p>
                                                    @if ($group->examples !== [])
                                                        <p style="margin:2px 0 0 18px;font-family:{!! $font !!};font-size:12px;line-height:17px;color:#cbd5e1;">
                                                            @foreach ($group->examples as $example)
                                                                @if ($example->issueShowUrl !== null)<a href="{{ $example->issueShowUrl }}" style="color:#fca5a5;text-decoration:underline;">{{ $example->label() }}</a>@else{{ $example->label() }}@endif
                                                                @if (! $loop->last)<span style="color:#6b7890;">&nbsp;|&nbsp;</span>@endif
                                                            @endforeach
                                                            @if ($group->remainingCount() > 0)
                                                                <span style="color:#94a3b8;">&nbsp;and {{ $group->remainingCount() }} more</span>
                                                            @endif
                                                        </p>
                                                    @endif
                                                @endforeach
                                                <p style="margin:9px 0 0 0;font-family:{!! $font !!};font-size:12px;line-height:16px;color:#6b7890;">
                                                    @php
                                                        $cardLinks = array_filter([
                                                            'View failure' => $source->failureIssueUrl,
                                                            ($source->status === Section::STATUS_MISSING ? 'Last run' : 'View run') => $source->status === Section::STATUS_ERRORS ? $source->findingsRunUrl() : $source->runShowUrl,
                                                            'Source' => $source->sourceShowUrl,
                                                        ]);
                                                    @endphp
                                                    @foreach ($cardLinks as $label => $url)<a href="{{ $url }}" style="{{ $link }}">{{ $label }}</a>@if (! $loop->last)<span style="color:#6b7890;">&nbsp;&nbsp;|&nbsp;&nbsp;</span>@endif @endforeach
                                                </p>
                                            </td>
                                        </tr>
                                    </table>
                                </td>
                            </tr>
                        @endforeach
                    @endif

                    {{-- Warnings: actionable but less prominent --}}
                    @if ($warnings !== [])
                        <tr>
                            <td style="padding:12px 2px 6px 2px;font-family:{!! $font !!};font-size:11px;line-height:14px;font-weight:bold;letter-spacing:1px;text-transform:uppercase;color:#fbbf24;">
                                <span aria-hidden="true">!&nbsp;</span>Warnings
                            </td>
                        </tr>
                        @foreach ($warnings as $source)
                            @php $tone = $tones[Report::SEVERITY_WARNING]; @endphp
                            <tr>
                                <td style="padding:0 0 8px 0;">
                                    <table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%" bgcolor="#121a2c" style="background-color:#121a2c;border:1px solid #233049;border-left:4px solid {{ $tone['solid'] }};border-radius:6px;">
                                        <tr>
                                            <td class="cc-pad" style="padding:10px 14px 11px 14px;">
                                                <p style="margin:0;font-family:{!! $font !!};font-size:14px;line-height:19px;color:#f1f5f9;">
                                                    <strong>{{ $source->name }}</strong>
                                                    <span style="color:{{ $tone['text'] }};font-weight:bold;">&nbsp;{{ Text::plural($source->warningFindingCount(), 'warning') }}</span>
                                                </p>
                                                @if ($source->status === Section::STATUS_INCOMPLETE)
                                                    <p style="margin:4px 0 0 0;font-family:{!! $font !!};font-size:13px;line-height:18px;color:#fde68a;">{{ $source->statusDetail }}</p>
                                                @endif
                                                @foreach ($source->groupsWithSeverity(Report::SEVERITY_WARNING) as $group)
                                                    <p style="margin:5px 0 0 0;font-family:{!! $font !!};font-size:13px;line-height:18px;color:#dbe4f0;">
                                                        {{ $group->message }}
                                                        <span style="color:{{ $tone['text'] }};">&nbsp;{{ Text::plural($group->count, 'issue') }}</span>
                                                        @if ($group->examples !== [])
                                                            <span style="color:#6b7890;">&nbsp;-&nbsp;</span>
                                                            @foreach ($group->examples as $example)
                                                                @if ($example->issueShowUrl !== null)<a href="{{ $example->issueShowUrl }}" style="color:#cbd5e1;text-decoration:underline;font-size:12px;">{{ $example->label() }}</a>@else<span style="font-size:12px;">{{ $example->label() }}</span>@endif{{ $loop->last ? '' : ',' }}
                                                            @endforeach
                                                            @if ($group->remainingCount() > 0)
                                                                <span style="color:#94a3b8;font-size:12px;">&nbsp;+{{ $group->remainingCount() }} more</span>
                                                            @endif
                                                        @endif
                                                    </p>
                                                @endforeach
                                                @if ($source->findingsRunUrl() !== null)
                                                    <p style="margin:7px 0 0 0;font-family:{!! $font !!};font-size:12px;line-height:16px;">
                                                        <a href="{{ $source->findingsRunUrl() }}" style="{{ $link }}">Review in Console</a>
                                                    </p>
                                                @endif
                                            </td>
                                        </tr>
                                    </table>
                                </td>
                            </tr>
                        @endforeach
                    @endif

                    {{-- Routine information and dataset changes, summarised --}}
                    @if ($routine !== [])
                        <tr>
                            <td style="padding:12px 2px 6px 2px;font-family:{!! $font !!};font-size:11px;line-height:14px;font-weight:bold;letter-spacing:1px;text-transform:uppercase;color:#93c5fd;">
                                <span aria-hidden="true" style="text-transform:none;">i&nbsp;</span>Information and changes
                            </td>
                        </tr>
                        <tr>
                            <td style="padding:0;">
                                <table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%" bgcolor="#121a2c" style="background-color:#121a2c;border:1px solid #233049;border-radius:6px;border-collapse:separate;">
                                    @foreach ($routine as $source)
                                        <tr>
                                            <td class="cc-pad" style="padding:9px 14px;font-family:{!! $font !!};font-size:13px;line-height:18px;color:#cbd5e1;{{ $loop->first ? '' : 'border-top:1px solid #233049;' }}">
                                                <strong style="color:#f1f5f9;">{{ $source->name }}</strong>
                                                @if ($source->recoveryDetail !== null)
                                                    <span style="display:inline-block;margin-left:4px;padding:0 6px;border:1px solid #2563eb;border-radius:8px;font-size:10px;line-height:15px;font-weight:bold;letter-spacing:0.5px;text-transform:uppercase;color:#93c5fd;">Recovered</span>
                                                @endif
                                                <br>{{ $source->recoveryDetail !== null ? Illuminate\Support\Str::after($report->routineSummary($source), 'Recovered: ') : $report->routineSummary($source) }}
                                                <span style="white-space:nowrap;">
                                                    @if ($source->changeCount() > 0 && $source->changesUrl !== null)
                                                        &nbsp;<a href="{{ $source->changesUrl }}" style="{{ $link }}font-size:12px;">Changes</a>
                                                    @endif
                                                    @if ($source->findingsRunUrl() !== null)
                                                        &nbsp;<a href="{{ $source->findingsRunUrl() }}" style="{{ $link }}font-size:12px;">Run</a>
                                                    @endif
                                                </span>
                                            </td>
                                        </tr>
                                    @endforeach
                                </table>
                            </td>
                        </tr>
                    @endif
                @endif

                {{-- Footer --}}
                <tr>
                    <td class="cc-pad" style="padding:16px 4px 4px 4px;font-family:{!! $font !!};font-size:12px;line-height:18px;color:#8b98b0;">
                        @php
                            $footerLinks = array_filter([
                                'Dashboard' => $report->dashboardUrl,
                                'Sources' => $report->sourcesUrl,
                                'Active issues' => $report->issuesUrl,
                                'Changes' => $report->changesUrl,
                            ]);
                        @endphp
                        @foreach ($footerLinks as $label => $url)<a href="{{ $url }}" style="{{ $link }}">{{ $label }}</a>@if (! $loop->last)<span style="color:#4b5870;">&nbsp;&nbsp;|&nbsp;&nbsp;</span>@endif @endforeach
                    </td>
                </tr>
                <tr>
                    <td class="cc-pad" style="padding:2px 4px 8px 4px;font-family:{!! $font !!};font-size:11px;line-height:16px;color:#64708a;">
                        @if ($report->periodLabel !== null){{ $report->periodLabel }}.@endif
                        Contextual Console daily monitoring summary.
                        @if ($report->profileUrl !== null)
                            Manage this email on your <a href="{{ $report->profileUrl }}" style="color:#8b98b0;text-decoration:underline;">Profile</a>.
                        @endif
                    </td>
                </tr>
            </table>
            <!--[if mso]></td></tr></table><![endif]-->
        </td>
    </tr>
</table>
</body>
</html>
