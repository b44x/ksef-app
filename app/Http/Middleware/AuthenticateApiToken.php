<?php

namespace App\Http\Middleware;

use App\Models\ApiToken;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** The API's login: "Authorization: Bearer ksef_…". The token belongs to one company, and so does everything it can see. */
class AuthenticateApiToken
{
    public function handle(Request $request, Closure $next): Response
    {
        $plain = (string) $request->bearerToken();
        $token = $plain === '' ? null : ApiToken::query()->where('token_hash', ApiToken::hash($plain))->first();
        if ($token === null) {
            return response()->json(['message' => 'Unauthenticated: send a valid token as "Authorization: Bearer <token>".'], 401);
        }

        // Once a minute is enough to see whether a token is still in use.
        if ($token->last_used_at === null || $token->last_used_at->lt(now()->subMinute())) {
            $token->forceFill(['last_used_at' => now()])->save();
        }
        app()->instance('api.company', $token->company);
        $request->attributes->set('api.can_write', $token->can_write);

        return $next($request);
    }
}
