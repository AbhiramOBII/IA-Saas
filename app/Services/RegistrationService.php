<?php

namespace App\Services;

use App\Mail\VerifyEmailOtp;
use App\Mail\WelcomeApproved;
use App\Models\EmailVerificationOtp;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

/**
 * Sign-up, email verification and code resend, shared by the web
 * registration pages and the desktop registration API so both follow
 * exactly the same rules and rate limits.
 */
class RegistrationService
{
    public const MAX_VERIFY_ATTEMPTS  = 5;   // wrong codes allowed per issued code
    public const RESEND_COOLDOWN      = 60;  // seconds between resends
    public const MAX_RESENDS_PER_HOUR = 5;

    // verify() results
    public const VERIFIED  = 'verified';
    public const INVALID   = 'invalid';
    public const EXPIRED   = 'expired';
    public const TOO_MANY  = 'too_many';
    public const NOT_FOUND = 'not_found';

    // resend() results
    public const SENT        = 'sent';
    public const COOLDOWN    = 'cooldown';
    public const MAIL_FAILED = 'mail_failed';

    public const LINKEDIN_PATTERN = '~^https://([a-z]{2,3}\.)?linkedin\.com/(in|pub|company)/[^\s/?#]+/?([?#].*)?$~i';

    /** Validation rules for a registration. */
    public function rules(?string $email = null): array
    {
        $unverified = $email ? $this->findUnverified($email) : null;

        return [
            'name'         => ['required', 'string', 'max:100'],
            'organization' => ['required', 'string', 'max:150'],
            'designation'  => ['required', 'string', 'max:100'],
            'linkedin_url' => ['nullable', 'string', 'max:255', 'regex:'.self::LINKEDIN_PATTERN],
            // An unverified account may register again with the same email.
            'email'        => ['required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($unverified?->id)],
            'password'     => ['required', 'confirmed', Password::min(8)->mixedCase()->numbers()],
        ];
    }

    public function messages(): array
    {
        return [
            'linkedin_url.regex' => 'Enter a LinkedIn profile URL, like https://www.linkedin.com/in/your-name.',
            'password.confirmed' => 'Passwords do not match.',
        ];
    }

    /**
     * Turn "linkedin.com/in/jane" or "http://www.linkedin.com/in/jane" into
     * "https://www.linkedin.com/in/jane". Empty values become null.
     */
    public static function normaliseLinkedin(?string $url): ?string
    {
        $url = trim((string) $url);

        if ($url === '') {
            return null;
        }

        $url = preg_replace('#^http://#i', 'https://', $url);

        if (! preg_match('#^https://#i', $url)) {
            $url = 'https://'.ltrim($url, '/');
        }

        return $url;
    }

    public function findUnverified(string $email): ?User
    {
        return User::where('email', $email)
            ->where('is_admin', false)
            ->whereNull('email_verified_at')
            // A blocked account must not come back by registering or verifying again.
            ->whereNotIn('status', User::BLOCKED_STATUSES)
            ->first();
    }

    /**
     * The reason this email may not register, when it belongs to an account
     * an admin has deactivated, disabled or rejected.
     *
     * @return array{code: string, message: string}|null
     */
    public function blockedReason(string $email): ?array
    {
        $user = User::where('email', trim($email))->where('is_admin', false)->first();

        if (! $user?->isBlocked()) {
            return null;
        }

        $state = $user->status === 'disabled' ? 'disabled' : 'deactivated';

        return [
            'code'    => $user->inactiveReason()['code'],
            'message' => "This email belongs to a {$state} account and cannot be registered again. Please contact support.",
        ];
    }

    /**
     * Create the account (or refresh an unverified one), issue a code and
     * email it. $data must already be validated with rules().
     *
     * @return array{0: User, 1: bool} the user, and whether the email was sent
     */
    public function register(array $data): array
    {
        $attributes = [
            'name'         => $data['name'],
            'organization' => $data['organization'],
            'designation'  => $data['designation'],
            'linkedin_url' => self::normaliseLinkedin($data['linkedin_url'] ?? null),
            'password'     => Hash::make($data['password']),
            'is_admin'     => false,
        ];

        $user = $this->findUnverified($data['email']);

        if ($user) {
            $user->update($attributes);
        } else {
            $user = User::create($attributes + ['email' => $data['email']]);
        }

        RateLimiter::clear($this->attemptsKey($user->email));

        return [$user, $this->sendCode($user)];
    }

    /**
     * Check a code. On success the email is verified, the account approved
     * and the welcome email sent.
     *
     * @return array{0: string, 1: ?User} one of the result constants, and the user when verified
     */
    public function verify(string $email, string $otp): array
    {
        $key = $this->attemptsKey($email);

        if (RateLimiter::tooManyAttempts($key, self::MAX_VERIFY_ATTEMPTS)) {
            return [self::TOO_MANY, null];
        }

        $user = $this->findUnverified($email);
        $record = EmailVerificationOtp::where('email', $email)->first();

        if (! $user || ! $record || ! hash_equals($record->otp, $otp)) {
            RateLimiter::hit($key, 600);

            if (RateLimiter::tooManyAttempts($key, self::MAX_VERIFY_ATTEMPTS)) {
                // Burn the code so it can't be guessed further.
                EmailVerificationOtp::where('email', $email)->delete();
                return [self::TOO_MANY, null];
            }

            return [$user ? self::INVALID : self::NOT_FOUND, null];
        }

        if ($record->isExpired()) {
            $record->delete();
            return [self::EXPIRED, null];
        }

        $user->update([
            'email_verified_at' => now(),
            'status'            => 'approved',
        ]);

        $record->delete();
        RateLimiter::clear($key);

        // A mail failure must not undo a successful verification.
        try {
            Mail::to($user->email)->send(new WelcomeApproved($user, config('app.download_url', '#')));
        } catch (\Throwable $e) {
            report($e);
        }

        return [self::VERIFIED, $user];
    }

    /**
     * Send a fresh code to an unverified account.
     *
     * @return array{0: string, 1: int} one of the result constants, and seconds to wait for COOLDOWN
     */
    public function resend(string $email): array
    {
        $user = $this->findUnverified($email);

        if (! $user) {
            return [self::NOT_FOUND, 0];
        }

        $cooldownKey = 'otp-resend-cooldown:'.strtolower($email);
        $hourlyKey   = 'otp-resend-hourly:'.strtolower($email);

        if (RateLimiter::tooManyAttempts($cooldownKey, 1)) {
            return [self::COOLDOWN, RateLimiter::availableIn($cooldownKey)];
        }

        if (RateLimiter::tooManyAttempts($hourlyKey, self::MAX_RESENDS_PER_HOUR)) {
            return [self::TOO_MANY, RateLimiter::availableIn($hourlyKey)];
        }

        RateLimiter::hit($cooldownKey, self::RESEND_COOLDOWN);
        RateLimiter::hit($hourlyKey, 3600);
        RateLimiter::clear($this->attemptsKey($email));

        return [$this->sendCode($user) ? self::SENT : self::MAIL_FAILED, 0];
    }

    private function sendCode(User $user): bool
    {
        $otp = EmailVerificationOtp::generate($user->email);

        try {
            Mail::to($user->email)->send(new VerifyEmailOtp($otp, $user->name));
            return true;
        } catch (\Throwable $e) {
            report($e);
            return false;
        }
    }

    private function attemptsKey(string $email): string
    {
        return 'otp-verify:'.strtolower($email);
    }
}
