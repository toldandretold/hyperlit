<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Security alert</title>
</head>
<body style="margin:0; padding:20px; background:#221F20; color:#ddd; font-family:monospace; font-size:13px;">
    <h2 style="color:#EF8D34;">Security alert: {{ $type }}</h2>

    <div style="margin-bottom:16px;">
        <div><span style="color:#888;">When:</span> {{ $at }}</div>
        <div><span style="color:#888;">IP:</span> {{ $ip ?? 'unknown' }}</div>
        <div><span style="color:#888;">User:</span> {{ $userName ?? 'anonymous' }}@if($userId) (id {{ $userId }})@endif</div>
        @if(!empty($book))<div><span style="color:#888;">Book:</span> {{ $book }}</div>@endif
        <div><span style="color:#888;">Event id:</span> {{ $eventId }}</div>
    </div>

    @if(!empty($context))
    <h3 style="color:#4EACAE;">Context</h3>
    <pre style="padding:12px; background:#2A2A2A; border-radius:6px; white-space:pre-wrap;">{{ json_encode($context, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) }}</pre>
    @endif

    <p style="color:#888;">
        Further <strong>{{ $type }}</strong> events in the next {{ $windowMinutes }} minutes are recorded but not mailed; they appear in tomorrow's digest.
        Triage on the droplet: <code>php artisan security:events --since=24h --type={{ $type }}</code>@if(!empty($ip)) and <code>php artisan security:events --since=7d --ip={{ $ip }}</code>@endif
    </p>
</body>
</html>
