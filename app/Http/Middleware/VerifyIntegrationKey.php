<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class VerifyIntegrationKey
{
    /**
     * Validate server-to-server integration API key via X-Integration-Key header.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $expectedKey = (string) config('services.integration.api_key', '');

        if ($expectedKey === '') {
            return response()->json([
                'success' => false,
                'message' => 'Integration API key is not configured on the server.',
            ], 503);
        }

        $providedKey = (string) $request->header('X-Integration-Key', '');

        if ($providedKey === '' || !hash_equals($expectedKey, $providedKey)) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized integration request.',
            ], 401);
        }

        return $next($request);
    }
}
