<?php

namespace App\Livewire\Auth;

use App\Mail\VerifyEmailOtp;
use App\Mail\WelcomeApproved;
use App\Models\EmailVerificationOtp;
use App\Models\User;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Attributes\Computed;
use Livewire\Component;

class VerifyOtp extends Component
{
    private const MAX_VERIFY_ATTEMPTS = 5;   // wrong codes allowed per issued code
    private const RESEND_COOLDOWN     = 60;  // seconds between resends
    private const MAX_RESENDS_PER_HOUR = 5;

    public string $otp   = '';
    public string $email = '';

    public bool $resent  = false;
    public ?string $mailError = null;

    public function mount(): void
    {
        $this->email = session('registered_email', '');

        if (empty($this->email)) {
            $this->redirect(route('register'), navigate: true);
            return;
        }

        if (session('otp_mail_failed')) {
            $this->mailError = 'We could not send your code just now. Please use "Resend code" in a moment.';
        }
    }

    #[Computed]
    public function maskedEmail(): string
    {
        [$local, $domain] = explode('@', $this->email);
        $masked = substr($local, 0, 2) . str_repeat('*', max(strlen($local) - 2, 3));
        return $masked . '@' . $domain;
    }

    public function verify(): void
    {
        $this->validate(['otp' => ['required', 'digits:6']]);

        $attemptsKey = $this->attemptsKey();

        if (RateLimiter::tooManyAttempts($attemptsKey, self::MAX_VERIFY_ATTEMPTS)) {
            $this->addError('otp', 'Too many incorrect codes. Please request a new code.');
            return;
        }

        $record = EmailVerificationOtp::where('email', $this->email)->first();

        if (! $record || ! hash_equals($record->otp, $this->otp)) {
            RateLimiter::hit($attemptsKey, 600);

            if (RateLimiter::tooManyAttempts($attemptsKey, self::MAX_VERIFY_ATTEMPTS)) {
                // Burn the code so it can't be guessed further.
                EmailVerificationOtp::where('email', $this->email)->delete();
                $this->addError('otp', 'Too many incorrect codes. Please request a new code.');
                return;
            }

            $this->addError('otp', 'Invalid code. Please check and try again.');
            return;
        }

        if ($record->isExpired()) {
            $record->delete();
            $this->addError('otp', 'This code has expired. Please request a new one.');
            return;
        }

        $user = User::where('email', $this->email)->first();

        if (! $user) {
            $record->delete();
            $this->redirect(route('register'), navigate: true);
            return;
        }

        // Mark email as verified and auto-approve
        $user->update([
            'email_verified_at' => now(),
            'status'            => 'approved',
        ]);

        $record->delete();
        RateLimiter::clear($attemptsKey);
        session()->forget('registered_email');

        // Send welcome email with download link. A mail failure must not
        // undo a successful verification.
        try {
            Mail::to($user->email)->send(
                new WelcomeApproved($user, config('app.download_url', '#'))
            );
        } catch (\Throwable $e) {
            report($e);
        }

        $this->redirect(route('auth.verified'), navigate: true);
    }

    public function resend(): void
    {
        $user = User::where('email', $this->email)->whereNull('email_verified_at')->first();

        if (! $user) {
            $this->redirect(route('register'), navigate: true);
            return;
        }

        $cooldownKey = 'otp-resend-cooldown:'.strtolower($this->email);
        $hourlyKey   = 'otp-resend-hourly:'.strtolower($this->email);

        if (RateLimiter::tooManyAttempts($cooldownKey, 1)) {
            $this->addError('otp', 'Please wait '.RateLimiter::availableIn($cooldownKey).' seconds before requesting another code.');
            return;
        }

        if (RateLimiter::tooManyAttempts($hourlyKey, self::MAX_RESENDS_PER_HOUR)) {
            $this->addError('otp', 'Too many codes requested. Please try again later.');
            return;
        }

        RateLimiter::hit($cooldownKey, self::RESEND_COOLDOWN);
        RateLimiter::hit($hourlyKey, 3600);

        $otp = EmailVerificationOtp::generate($user->email);
        RateLimiter::clear($this->attemptsKey());

        $this->otp       = '';
        $this->resent    = false;
        $this->mailError = null;

        try {
            Mail::to($user->email)->send(new VerifyEmailOtp($otp, $user->name));
            $this->resent = true;
        } catch (\Throwable $e) {
            report($e);
            $this->mailError = 'We could not send your code just now. Please try again in a minute.';
        }
    }

    private function attemptsKey(): string
    {
        return 'otp-verify:'.strtolower($this->email);
    }

    public function render()
    {
        return view('livewire.auth.verify-otp')
            ->layout('layouts.user-auth', ['title' => 'Verify Email']);
    }
}
