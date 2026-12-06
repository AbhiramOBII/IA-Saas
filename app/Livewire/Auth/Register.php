<?php

namespace App\Livewire\Auth;

use App\Mail\VerifyEmailOtp;
use App\Models\EmailVerificationOtp;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Livewire\Component;

class Register extends Component
{
    private const MAX_PER_HOUR = 10; // registrations per IP per hour

    public string $name            = '';
    public string $organization    = '';
    public string $designation     = '';
    public string $email           = '';
    public string $password        = '';
    public string $password_confirmation = '';
    public bool   $terms           = false;

    protected function rules(): array
    {
        // An account that registered but never verified its email may
        // register again with the same address: we update it and send a
        // new code, instead of leaving the user stuck.
        $unverified = $this->unverifiedUser();

        return [
            'name'         => ['required', 'string', 'max:100'],
            'organization' => ['required', 'string', 'max:150'],
            'designation'  => ['required', 'string', 'max:100'],
            'email'        => ['required', 'email', Rule::unique('users', 'email')->ignore($unverified?->id)],
            'password'     => ['required', 'confirmed', Password::min(8)->mixedCase()->numbers()],
            'terms'        => ['accepted'],
        ];
    }

    protected array $messages = [
        'terms.accepted'  => 'You must accept the Terms of Use to continue.',
        'password.confirmed' => 'Passwords do not match.',
    ];

    public function register(): void
    {
        $key = 'register:'.request()->ip();

        if (RateLimiter::tooManyAttempts($key, self::MAX_PER_HOUR)) {
            throw ValidationException::withMessages([
                'email' => 'Too many registration attempts. Please try again later.',
            ]);
        }

        $this->validate();
        RateLimiter::hit($key, 3600);

        $attributes = [
            'name'         => $this->name,
            'organization' => $this->organization,
            'designation'  => $this->designation,
            'password'     => Hash::make($this->password),
            'is_admin'     => false,
        ];

        $user = $this->unverifiedUser();

        if ($user) {
            $user->update($attributes);
        } else {
            $user = User::create($attributes + ['email' => $this->email]);
        }

        $otp = EmailVerificationOtp::generate($user->email);

        // Keep the email across page reloads until verification succeeds.
        session()->put('registered_email', $user->email);

        try {
            Mail::to($user->email)->send(new VerifyEmailOtp($otp, $user->name));
        } catch (\Throwable $e) {
            report($e);
            session()->flash('otp_mail_failed', true);
        }

        $this->redirect(route('auth.verify-otp'), navigate: true);
    }

    private function unverifiedUser(): ?User
    {
        if ($this->email === '') {
            return null;
        }

        return User::where('email', $this->email)
            ->where('is_admin', false)
            ->whereNull('email_verified_at')
            ->first();
    }

    public function render()
    {
        return view('livewire.auth.register')
            ->layout('layouts.user-auth', ['title' => 'Create Account']);
    }
}
