<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\IssuesDeviceTokens;
use App\Http\Controllers\Controller;
use App\Services\PasswordResetService as Pw;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * Forgot password from the desktop app:
 *
 *  POST /api/auth/forgot-password  - Email a 6-digit reset code (same reply for every email)
 *  POST /api/auth/reset-password   - Set a new password with the code; with mac_address also signs in
 */
class PasswordResetController extends Controller
{
    use IssuesDeviceTokens;

    public function __construct(private readonly Pw $passwords) {}

    // ----------------------------------------------------------------
    //  POST /api/auth/forgot-password
    //  Body: { email }
    // ----------------------------------------------------------------
    public function forgot(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'email' => ['required', 'email', 'max:255'],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => 'Validation failed.',
                'errors'  => $validator->errors(),
            ], 422);
        }

        [$result, $wait] = $this->passwords->request($request->email);

        if ($result !== Pw::REQUESTED) {
            return response()->json([
                'message'     => $result === Pw::COOLDOWN
                    ? "Please wait {$wait} seconds before requesting another code."
                    : 'Too many codes requested. Try again later.',
                'retry_after' => $wait,
            ], 429)->header('Retry-After', (string) $wait);
        }

        // Same answer whether or not the email has an account.
        return response()->json([
            'message'         => 'If an active account uses this email, a 6-digit reset code has been sent to it.',
            'code_expires_in' => Pw::CODE_TTL_MINUTES * 60,
        ]);
    }

    // ----------------------------------------------------------------
    //  POST /api/auth/reset-password
    //  Body: { email, code, password, password_confirmation, mac_address? }
    // ----------------------------------------------------------------
    public function reset(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'email'       => ['required', 'email', 'max:255'],
            'code'        => ['required', 'digits:6'],
            'password'    => Pw::passwordRules(),
            'mac_address' => ['nullable', 'string', 'regex:'.self::MAC_REGEX],
        ], [
            'password.confirmed' => 'Passwords do not match.',
            'mac_address.regex'  => 'The MAC address format is invalid.',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => 'Validation failed.',
                'errors'  => $validator->errors(),
            ], 422);
        }

        [$result, $user] = $this->passwords->reset($request->email, $request->code, $request->password);

        if ($result === Pw::TOO_MANY) {
            return response()->json([
                'message' => 'Too many incorrect codes. Request a new code.',
                'code'    => 'reset_code_locked',
            ], 429);
        }

        if ($result !== Pw::RESET) {
            $message = $result === Pw::EXPIRED
                ? 'This code has expired. Request a new one.'
                : 'Invalid code, or no reset was requested for this email.';

            return response()->json([
                'message' => $message,
                'code'    => $result === Pw::EXPIRED ? 'reset_code_expired' : 'reset_code_invalid',
                'errors'  => ['code' => [$message]],
            ], 422);
        }

        $body = ['message' => 'Password changed. All devices have been signed out.'];

        // Sign the user straight back in on this device when it sends its MAC.
        if ($request->filled('mac_address')) {
            $body += $this->tokenPayload($user, $request->mac_address);
        }

        return response()->json($body);
    }
}
