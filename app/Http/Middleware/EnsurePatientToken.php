<?php

namespace App\Http\Middleware;

use App\Models\Patient;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsurePatientToken
{
    public function handle(Request $request, Closure $next): Response
    {
        $actor = $request->user();

        if (! $actor instanceof Patient || ! $actor->tokenCan('patient:read')) {
            return response()->json([
                'success' => false,
                'message' => 'Akses hanya untuk pasien terverifikasi.',
            ], 403);
        }

        return $next($request);
    }
}
