<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\IssuesDeviceTokens;
use App\Http\Controllers\Controller;
use App\Http\Middleware\VerifyMacAddress;
use App\Models\TokenMacBinding;
use App\Models\User;
use App\Support\BearerTokenLookup;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;

class AuthController extends Controller
{
    use IssuesDeviceTokens;

    /** Seconds the desktop app should wait between background status checks. */
    private const STATUS_INTERVAL = 300;

    // ----------------------------------------------------------------
    //  POST /api/auth/login
    //  Body: { email, password, mac_address }
    // ----------------------------------------------------------------
    public function login(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'email'       => 'required|email',
            'password'    => 'required|string',
            'mac_address' => ['required', 'string', 'regex:'.self::MAC_REGEX],
        ], [
            'mac_address.required' => 'A MAC address is required to identify this device.',
            'mac_address.regex'    => 'The MAC address format is invalid.',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => 'Validation failed.',
                'errors'  => $validator->errors(),
            ], 422);
        }

        // 1. Verify credentials
        $user = User::where('email', $request->email)->first();

        if (! $user || ! Hash::check($request->password, $user->password)) {
            return response()->json(['message' => 'Invalid email or password.'], 401);
        }

        // 2. Email must be verified
        if (! $user->email_verified_at) {
            return response()->json(['message' => 'Please verify your email address before signing in.'], 403);
        }

        // 3. Account must be active
        if ($user->status !== 'approved') {
            return response()->json(['message' => $this->inactiveMessage($user->status)], 403);
        }

        // 4. Issue a token directly (no OAuth round-trip) and bind it to the device
        return $this->issueToken($user, $request->mac_address);
    }

    // ----------------------------------------------------------------
    //  POST /api/auth/refresh
    //  Header: Authorization: Bearer <token>, X-Mac-Address: <mac>
    //  Rotates the current token for a fresh one on the same device.
    //  (auth:api + verify.mac run before this.)
    // ----------------------------------------------------------------
    public function refresh(Request $request): JsonResponse
    {
        $user      = $request->user();
        $oldToken  = $user->token();
        $clientMac = $request->header('X-Mac-Address') ?? $request->input('mac_address');

        // Issue the replacement token bound to the same device
        $response = $this->issueToken($user, $clientMac);

        // Revoke the old token + its MAC binding
        TokenMacBinding::where('token_id', $oldToken->id)->delete();
        $oldToken->revoke();

        return $response;
    }

    // ----------------------------------------------------------------
    //  POST /api/auth/logout
    //  Header: Authorization: Bearer <token>, X-Mac-Address: <mac>
    // ----------------------------------------------------------------
    public function logout(Request $request): JsonResponse
    {
        $token = $request->user()->token();

        TokenMacBinding::where('token_id', $token->id)->delete();
        $token->revoke();

        return response()->json(['message' => 'Logged out successfully.']);
    }

    // ----------------------------------------------------------------
    //  GET /api/auth/me
    //  Header: Authorization: Bearer <token>, X-Mac-Address: <mac>
    // ----------------------------------------------------------------
    public function me(Request $request): JsonResponse
    {
        $user = $request->user();

        return response()->json([
            'id'           => $user->id,
            'name'         => $user->name,
            'email'        => $user->email,
            'organization' => $user->organization,
            'designation'  => $user->designation,
            'linkedin_url' => $user->linkedin_url,
            'status'       => $user->status,
        ]);
    }

    // ----------------------------------------------------------------
    //  GET /api/auth/status
    //  Header: Authorization: Bearer <token>, X-Mac-Address: <mac>
    //  Polled by the desktop app in the background. Answers 200 for any
    //  token we issued, even one that was revoked when an admin disabled
    //  the account, so the app learns why it must stop.
    // ----------------------------------------------------------------
    public function status(Request $request, BearerTokenLookup $tokens, VerifyMacAddress $verifyMac): JsonResponse
    {
        $token = $tokens->find($request->bearerToken());
        $user  = $token ? User::find($token->user_id) : null;

        if (! $user) {
            return $this->unknownToken();
        }

        // A revoked token has lost its device binding, so there is no MAC to
        // check. It only reveals the account's status, nothing personal.
        if ($token->revoked) {
            return $this->statusPayload($user, false);
        }

        // Live token: same guard and device check as every other endpoint
        Auth::shouldUse('api');

        if (! $request->user()) {
            return $this->unknownToken();
        }

        return $verifyMac->handle($request, fn () => $this->statusPayload($user, $user->isActive()));
    }

    // ----------------------------------------------------------------
    //  Helpers
    // ----------------------------------------------------------------

    private function unknownToken(): JsonResponse
    {
        return response()->json([
            'message' => 'Unauthenticated.',
            'code'    => 'token_invalid',
        ], 401);
    }

    private function statusPayload(User $user, bool $sessionValid): JsonResponse
    {
        $active = $user->isActive();

        [$code, $message] = match (true) {
            $active && $sessionValid       => [null, 'Your account is active.'],
            $active                        => ['session_revoked', 'Your session has ended. Please sign in again.'],
            $user->status === 'approved'   => ['email_unverified', 'Please verify your email address before signing in.'],
            default                        => ['account_'.$user->status, $this->inactiveMessage($user->status)],
        };

        return response()->json([
            'active'         => $active,
            'session_valid'  => $sessionValid,
            'status'         => $user->status,
            'code'           => $code,
            'message'        => $message,
            'check_again_in' => self::STATUS_INTERVAL,
        ]);
    }

    private function inactiveMessage(string $status): string
    {
        return match ($status) {
            'pending'     => 'Your account is awaiting admin approval.',
            'disabled'    => 'Your account has been temporarily disabled. Please contact support.',
            'deactivated',
            'rejected'    => 'Your account has been deactivated. Please contact support.',
            default       => 'Your account is not active.',
        };
    }
}
