<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Creating anything through the API needs a token that was made with that permission. */
class RequireApiWrite
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->attributes->get('api.can_write') !== true) {
            return response()->json(['message' => 'This token is read-only. Make one that may create drafts in Integrations.'], 403);
        }

        return $next($request);
    }
}
