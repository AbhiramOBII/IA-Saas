<?php

namespace App\Services;

use App\Mail\PasswordChanged;
use App\Mail\PasswordResetCode;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rules\Password;

use function Illuminate\Support\defer;

/**
 * Forgot password for the desktop app: email a 6-digit code, then set a new
 * password with that code.
 *
 * Nothing here tells a caller whether an email has an account: requests for
 * unknown, unverified, inactive and admin emails get the same answer and the
 * same rate limits, and simply never receive a code.
 *
 * Codes are stored hashed in password_reset_tokens, expire after
 * CODE_TTL_MINUTES, and are burned after MAX_ATTEMPTS wrong guesses.
 */
class PasswordResetService
{
    public const CODE_TTL_MINUTES     = 15;
    public const MAX_ATTEMPTS         = 5;   // wrong codes allowed per issued code
    public const REQUEST_COOLDOWN     = 60;  // seconds between code requests per email
    public const MAX_REQUESTS_PER_HOUR = 5;

    // request() results
    public const REQUESTED = 'requested';
    public const COOLDOWN  = 'cooldown';
    public const TOO_MANY  = 'too_many';

    // reset() results
    public const RESET   = 'reset';
    public const INVALID = 'invalid';
    public const EXPIRED = 'expired';
    // (TOO_MANY is shared)

    private const TABLE = 'password_reset_tokens';

    /** Validation rules for the new password; the same as at sign-up. */
    public static function passwordRules(): array
    {
        return ['required', 'confirmed', Password::min(8)->mixedCase()->numbers()];
    }

    /**
     * Email a reset code if the address belongs to an active desktop account.
     *
     * @return array{0: string, 1: int} one of the result constants, and seconds to wait when limited
     */
    public function request(string $email): array
    {
        $email       = $this->normalise($email);
        $cooldownKey = 'pw-reset-cooldown:'.$email;
        $hourlyKey   = 'pw-reset-hourly:'.$email;

        // Limits apply to every email, known or not, so they reveal nothing.
        if (RateLimiter::tooManyAttempts($cooldownKey, 1)) {
            return [self::COOLDOWN, RateLimiter::availableIn($cooldownKey)];
        }

        if (RateLimiter::tooManyAttempts($hourlyKey, self::MAX_REQUESTS_PER_HOUR)) {
            return [self::TOO_MANY, RateLimiter::availableIn($hourlyKey)];
        }

        RateLimiter::hit($cooldownKey, self::REQUEST_COOLDOWN);
        RateLimiter::hit($hourlyKey, 3600);

        $user = $this->findEligible($email);

        // Hash a code for every email so that real accounts don't answer
        // measurably slower than unknown ones.
        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $hash = Hash::make($code);

        if ($user) {
            DB::table(self::TABLE)->updateOrInsert(
                ['email' => $user->email],
                ['token' => $hash, 'created_at' => now()],
            );

            RateLimiter::clear($this->attemptsKey($email));

            // Send after the response has gone out, for the same reason. A
            // mail failure is logged, not returned: a different answer for
            // real accounts would reveal that they exist.
            defer(function () use ($user, $code) {
                try {
                    Mail::to($user->email)->send(new PasswordResetCode($code, $user->name, self::CODE_TTL_MINUTES));
                } catch (\Throwable $e) {
                    report($e);
                }
            });
        }

        return [self::REQUESTED, 0];
    }

    /**
     * Set a new password with an emailed code. On success every API token of
     * the user is revoked and a "password changed" email is sent.
     *
     * @return array{0: string, 1: ?User} one of the result constants, and the user on success
     */
    public function reset(string $email, string $code, string $password): array
    {
        $email = $this->normalise($email);
        $key   = $this->attemptsKey($email);

        if (RateLimiter::tooManyAttempts($key, self::MAX_ATTEMPTS)) {
            return [self::TOO_MANY, null];
        }

        $user   = $this->findEligible($email);
        $record = $user ? DB::table(self::TABLE)->where('email', $user->email)->first() : null;

        // Always run one hash check so unknown emails take as long as real ones.
        $valid = Hash::check($code, $record->token ?? self::dummyHash()) && $record !== null;

        if (! $valid) {
            RateLimiter::hit($key, 3600);

            if (RateLimiter::tooManyAttempts($key, self::MAX_ATTEMPTS)) {
                // Burn the code so it can't be guessed further.
                if ($user) {
                    DB::table(self::TABLE)->where('email', $user->email)->delete();
                }

                return [self::TOO_MANY, null];
            }

            return [self::INVALID, null];
        }

        if (now()->subMinutes(self::CODE_TTL_MINUTES)->greaterThan($record->created_at)) {
            DB::table(self::TABLE)->where('email', $user->email)->delete();

            return [self::EXPIRED, null];
        }

        $user->forceFill([
            'password'       => Hash::make($password),
            'remember_token' => null,
        ])->save();

        DB::table(self::TABLE)->where('email', $user->email)->delete();
        RateLimiter::clear($key);

        // Sign out every device: whoever knew the old password loses access.
        $user->revokeAllTokens();

        try {
            Mail::to($user->email)->send(new PasswordChanged($user->name));
        } catch (\Throwable $e) {
            report($e);
        }

        return [self::RESET, $user];
    }

    private static function dummyHash(): string
    {
        static $hash;

        return $hash ??= Hash::make(\Illuminate\Support\Str::random(16));
    }

    /** Desktop accounts that may reset: verified, approved, not admin. */
    private function findEligible(string $email): ?User
    {
        $user = User::where('email', $email)->where('is_admin', false)->first();

        return $user && $user->isActive() ? $user : null;
    }

    private function normalise(string $email): string
    {
        return strtolower(trim($email));
    }

    private function attemptsKey(string $email): string
    {
        return 'pw-reset-verify:'.$email;
    }
}
