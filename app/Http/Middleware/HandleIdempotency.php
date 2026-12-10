<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class HandleIdempotency
{
    private const MUTATING_METHODS = ['POST', 'PUT', 'PATCH', 'DELETE'];

    public function handle(Request $request, Closure $next): Response
    {
        if (! in_array(strtoupper($request->method()), self::MUTATING_METHODS, true)) {
            return $next($request);
        }

        $key = trim((string) $request->header('X-Idempotency-Key', ''));
        if ($key === '' || strlen($key) > 100) {
            return $next($request);
        }

        $userId = $request->user()?->id ? (string) $request->user()->id : null;
        $method = strtoupper($request->method());
        $path = '/'.ltrim($request->path(), '/');

        $existing = DB::table('idempotency_keys')
            ->where('user_id', $userId)
            ->where('idempotency_key', $key)
            ->where('method', $method)
            ->where('path', $path)
            ->first();

        if ($existing) {
            return response($existing->response_body, (int) $existing->status_code, [
                'Content-Type' => 'application/json',
                'X-Idempotent-Replay' => 'true',
            ]);
        }

        $response = $next($request);

        $status = $response->getStatusCode();
        if ($status >= 200 && $status < 300) {
            $body = (string) $response->getContent();
            if ($body !== '' && json_decode($body, true) !== null) {
                try {
                    DB::table('idempotency_keys')->insert([
                        'user_id' => $userId,
                        'idempotency_key' => $key,
                        'method' => $method,
                        'path' => $path,
                        'status_code' => $status,
                        'response_body' => $body,
                        'created_at' => now(),
                    ]);
                } catch (QueryException) {
                    // Abaikan race condition jika dua retry identik masuk bersamaan.
                }
            }
        }

        return $response;
    }
}
