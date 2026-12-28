<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\IssuesDeviceTokens;
use App\Http\Controllers\Controller;
use App\Services\RegistrationService as Reg;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * Sign-up from the desktop app. Same rules as the web form:
 *
 *  POST /api/auth/register      - Create the account and email a 6-digit code
 *  POST /api/auth/verify-email  - Confirm the code; with mac_address also signs in
 *  POST /api/auth/resend-otp    - Email a new code (60 s cooldown)
 */
class RegistrationController extends Controller
{
    use IssuesDeviceTokens;

    public function __construct(private readonly Reg $registration) {}

    // ----------------------------------------------------------------
    //  POST /api/auth/register
    //  Body: { name, organization, designation, email, password,
    //          password_confirmation, linkedin_url?, terms_accepted }
    // ----------------------------------------------------------------
    public function register(Request $request): JsonResponse
    {
        if (is_string($request->input('email'))
            && $reason = $this->registration->blockedReason($request->input('email'))) {
            return response()->json([
                'message' => $reason['message'],
                'code'    => $reason['code'],
                'errors'  => ['email' => [$reason['message']]],
            ], 403);
        }

        $input = $request->all();
        $input['linkedin_url'] = Reg::normaliseLinkedin($request->input('linkedin_url'));

        $validator = Validator::make(
            $input,
            $this->registration->rules((string) $request->input('email'))
                + ['terms_accepted' => ['accepted']],
            $this->registration->messages()
                + ['terms_accepted.accepted' => 'The user must accept the Terms of Use.'],
        );

        if ($validator->fails()) {
            return response()->json([
                'message' => 'Validation failed.',
                'errors'  => $validator->errors(),
            ], 422);
        }

        [$user, $mailSent] = $this->registration->register($validator->validated());

        return response()->json([
            'message' => $mailSent
                ? 'Account created. Enter the 6-digit code sent to your email.'
                : 'Account created, but the code could not be emailed. Call resend-otp in a minute.',
            'email'          => $user->email,
            'status'         => 'pending_verification',
            'code_sent'      => $mailSent,
            'code_expires_in'=> 600,
        ], 201);
    }

    // ----------------------------------------------------------------
    //  POST /api/auth/verify-email
    //  Body: { email, otp, mac_address? }
    // ----------------------------------------------------------------
    public function verifyEmail(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'email'       => ['required', 'email'],
            'otp'         => ['required', 'digits:6'],
            'mac_address' => ['nullable', 'string', 'regex:'.self::MAC_REGEX],
        ], [
            'mac_address.regex' => 'The MAC address format is invalid.',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => 'Validation failed.',
                'errors'  => $validator->errors(),
            ], 422);
        }

        [$result, $user] = $this->registration->verify($request->email, $request->otp);

        if ($result === Reg::TOO_MANY) {
            return response()->json([
                'message' => 'Too many incorrect codes. Request a new code.',
                'code'    => 'otp_locked',
            ], 429);
        }

        if ($result !== Reg::VERIFIED) {
            $message = $result === Reg::EXPIRED
                ? 'This code has expired. Request a new one.'
                : 'Invalid code, or no account is waiting for verification with this email.';

            return response()->json([
                'message' => $message,
                'code'    => $result === Reg::EXPIRED ? 'otp_expired' : 'otp_invalid',
                'errors'  => ['otp' => [$message]],
            ], 422);
        }

        $body = [
            'message' => 'Email verified. The account is active.',
            'status'  => $user->status,
        ];

        // Sign the user straight in when the app sends its MAC address.
        if ($request->filled('mac_address')) {
            $body += $this->tokenPayload($user, $request->mac_address);
        }

        return response()->json($body);
    }

    // ----------------------------------------------------------------
    //  POST /api/auth/resend-otp
    //  Body: { email }
    // ----------------------------------------------------------------
    public function resendOtp(Request $request): JsonResponse
    {
        $request->validate(['email' => ['required', 'email']]);

        [$result, $wait] = $this->registration->resend($request->email);

        if (in_array($result, [Reg::COOLDOWN, Reg::TOO_MANY], true)) {
            return response()->json([
                'message'     => $result === Reg::COOLDOWN
                    ? "Please wait {$wait} seconds before requesting another code."
                    : 'Too many codes requested. Try again later.',
                'retry_after' => $wait,
            ], 429)->header('Retry-After', (string) $wait);
        }

        if ($result === Reg::MAIL_FAILED) {
            return response()->json([
                'message' => 'The code could not be emailed. Try again in a minute.',
            ], 503);
        }

        // Same answer whether or not the email has a pending account.
        return response()->json([
            'message' => 'If this email is waiting for verification, a new code has been sent.',
        ]);
    }
}
