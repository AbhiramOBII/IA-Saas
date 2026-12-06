<?php

namespace App\Http\Middleware;

use App\Models\TokenMacBinding;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Rejects API requests from users whose account is no longer active
 * (disabled, deactivated, rejected, pending or unverified) and revokes
 * the token they used, so a long-lived desktop token stops working as
 * soon as an admin changes the account's status.
 */
class EnsureActiveUser
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user && ! $user->isActive()) {
            $token = $user->token();

            if ($token) {
                TokenMacBinding::where('token_id', $token->id)->delete();
                optional($token->refreshToken)->revoke();
                $token->revoke();
            }

            return response()->json([
                'message' => 'Your account is no longer active. Please contact support.',
                'code'    => 'account_inactive',
            ], 403);
        }

        return $next($request);
    }
}
