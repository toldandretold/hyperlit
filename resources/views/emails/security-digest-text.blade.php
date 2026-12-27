Security digest
{{ $since }} → {{ $until }}

@if($total === 0)
Quiet: no security events recorded. (This mail arriving is the scheduler's heartbeat.)
@else
By type ({{ $total }} events)
@foreach($byType as $row)
{{ str_pad((string) $row['events'], 7, ' ', STR_PAD_LEFT) }}  {{ $row['type'] }}@if($row['rows'] !== $row['events']) ({{ $row['rows'] }} rows)@endif @if(in_array($row['type'], $alertTypes, true))  [alert type]@endif

@endforeach
@if(!empty($topIps))

Top IPs
@foreach($topIps as $row)
{{ str_pad((string) $row['events'], 7, ' ', STR_PAD_LEFT) }}  {{ $row['ip'] }}  {{ $row['types'] }}
@endforeach
@endif
@if(!empty($notable))

Notable events
@foreach($notable as $e)
{{ $e['type'] }} {{ $e['created_at'] }} ip {{ $e['ip_address'] ?? '-' }} user {{ $e['user_name'] ?? 'anon' }}@if($e['book']) book {{ $e['book'] }}@endif @if($e['count'] > 1) x{{ $e['count'] }}@endif

@if($e['context'])  {!! $e['context'] !!}
@endif
@endforeach
@endif
@endif

Triage: php artisan security:events --since=24h (filters: --type --ip --book --user).
