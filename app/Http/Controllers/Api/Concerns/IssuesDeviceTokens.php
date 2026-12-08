<?php

namespace App\Http\Controllers\Api\Concerns;

use App\Models\TokenMacBinding;
use App\Models\User;
use Illuminate\Http\JsonResponse;

trait IssuesDeviceTokens
{
    // MAC address: AA:BB:CC:DD:EE:FF | AA-BB-CC-DD-EE-FF | AABBCCDDEEFF
    protected const MAC_REGEX = '/^([0-9A-Fa-f]{2}[:\-]){5}([0-9A-Fa-f]{2})$|^[0-9A-Fa-f]{12}$/';

    /** Token payload: a personal access token bound to the given MAC address. */
    protected function tokenPayload(User $user, string $mac): array
    {
        $result = $user->createToken('desktop-app');
        $token  = $result->token;

        TokenMacBinding::bind($token->id, $mac);

        $expiresIn = $token->expires_at
            ? (int) round(now()->diffInSeconds($token->expires_at, false))
            : null;

        return [
            'token_type'   => 'Bearer',
            'access_token' => $result->accessToken,
            'expires_in'   => $expiresIn,
            'user' => [
                'id'    => $user->id,
                'name'  => $user->name,
                'email' => $user->email,
            ],
        ];
    }

    protected function issueToken(User $user, string $mac, int $status = 200): JsonResponse
    {
        return response()->json($this->tokenPayload($user, $mac), $status);
    }
}
