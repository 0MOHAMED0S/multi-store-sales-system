<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RequireIdempotencyKey
{
    public function handle(Request $request, Closure $next): Response
    {
        $key = $request->header('Idempotency-Key');

        if (! is_string($key) || trim($key) === '') {
            return response()->json([
                'message' => 'The Idempotency-Key header is required.',
                'error_code' => 'IDEMPOTENCY_KEY_MISSING',
            ], 400);
        }

        $trimmed = trim($key);
        if (mb_strlen($trimmed) > 128) {
            return response()->json([
                'message' => 'The Idempotency-Key header must not exceed 128 characters.',
                'error_code' => 'IDEMPOTENCY_KEY_INVALID',
            ], 422);
        }

        $request->attributes->set('idempotency_key', $trimmed);

        return $next($request);
    }
}
