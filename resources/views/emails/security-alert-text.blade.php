Security alert: {{ $type }}

When: {{ $at }}
IP: {{ $ip ?? 'unknown' }}
User: {{ $userName ?? 'anonymous' }}@if($userId) (id {{ $userId }})@endif

@if(!empty($book))Book: {{ $book }}
@endif
Event id: {{ $eventId }}
@if(!empty($context))

Context:
{!! json_encode($context, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) !!}
@endif

Further {{ $type }} events in the next {{ $windowMinutes }} minutes are recorded but not mailed; they appear in tomorrow's digest.
Triage on the droplet: php artisan security:events --since=24h --type={{ $type }}
@if(!empty($ip))php artisan security:events --since=7d --ip={{ $ip }}
@endif
