<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Security digest</title>
</head>
<body style="margin:0; padding:20px; background:#221F20; color:#ddd; font-family:monospace; font-size:13px;">
    <h2 style="color:#EF8D34;">Security digest</h2>
    <div style="color:#888; margin-bottom:16px;">{{ $since }} → {{ $until }}</div>

    @if($total === 0)
        <p>Quiet: no security events recorded. (This mail arriving is the scheduler's heartbeat.)</p>
    @else
        <h3 style="color:#4EACAE;">By type ({{ $total }} events)</h3>
        @foreach($byType as $row)
            <div>{{ str_pad((string) $row['events'], 7, ' ', STR_PAD_LEFT) }}  {{ $row['type'] }}@if($row['rows'] !== $row['events']) ({{ $row['rows'] }} rows)@endif @if(in_array($row['type'], $alertTypes, true))<span style="color:#EF8D34;">  ⚠ alert type</span>@endif</div>
        @endforeach

        @if(!empty($topIps))
        <h3 style="color:#4EACAE;">Top IPs</h3>
        @foreach($topIps as $row)
            <div>{{ str_pad((string) $row['events'], 7, ' ', STR_PAD_LEFT) }}  {{ $row['ip'] }}  <span style="color:#888;">{{ $row['types'] }}</span></div>
        @endforeach
        @endif

        @if(!empty($notable))
        <h3 style="color:#4EACAE;">Notable events</h3>
        @foreach($notable as $e)
            <div style="margin-bottom:6px;">
                <span style="color:#EF8D34;">{{ $e['type'] }}</span> {{ $e['created_at'] }}
                ip {{ $e['ip_address'] ?? '—' }} user {{ $e['user_name'] ?? 'anon' }}@if($e['book']) book {{ $e['book'] }}@endif @if($e['count'] > 1) ×{{ $e['count'] }}@endif
                @if($e['context'])<div style="color:#888; word-break:break-all;">{{ $e['context'] }}</div>@endif
            </div>
        @endforeach
        @endif
    @endif

    <p style="color:#888; margin-top:20px;">Triage: <code>php artisan security:events --since=24h</code> (filters: --type --ip --book --user).</p>
</body>
</html>
