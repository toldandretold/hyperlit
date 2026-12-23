<?php

namespace App\Http\Middleware;

use App\Services\Security\SecurityEvent;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RequireAdmin
{
    public function handle(Request $request, Closure $next): Response
    {
        if (!$request->user() || !$request->user()->isAdmin()) {
            SecurityEvent::record(SecurityEvent::ACCESS_ADMIN_DENIED, [
                'surface' => 'api',
                'method' => $request->method(),
                'uri' => $request->path(),
            ]);
            abort(403, 'Admin access required.');
        }

        $response = $next($request);

        // Every operator call, GETs included: admin traffic is tiny, and a hijacked admin
        // session is exactly what this trail has to reconstruct. No payloads.
        SecurityEvent::record(SecurityEvent::MAINTAINER_ACTION, [
            'method' => $request->method(),
            'uri' => $request->path(),
            'status' => $response->getStatusCode(),
        ]);

        return $response;
    }
}
