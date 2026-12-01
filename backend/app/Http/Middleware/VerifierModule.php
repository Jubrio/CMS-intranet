<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class VerifierModule
{
    public function handle(Request $request, Closure $next, string $code): Response
    {
        $actif = $request->user()?->moduleActif($code) ?? false;

        if (! $actif) {
            return response()->json(['message' => 'Module désactivé.'], 403); // RG10
        }

        return $next($request);
    }
}
