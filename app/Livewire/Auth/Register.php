<?php

namespace App\Livewire\Auth;

use App\Services\RegistrationService;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Livewire\Component;

class Register extends Component
{
    private const MAX_PER_HOUR = 10; // registrations per IP per hour

    public string $name            = '';
    public string $organization    = '';
    public string $designation     = '';
    public string $linkedin_url    = '';
    public string $email           = '';
    public string $password        = '';
    public string $password_confirmation = '';
    public bool   $terms           = false;

    protected function rules(): array
    {
        return app(RegistrationService::class)->rules($this->email)
            + ['terms' => ['accepted']];
    }

    protected function messages(): array
    {
        return app(RegistrationService::class)->messages()
            + ['terms.accepted' => 'You must accept the Terms of Use to continue.'];
    }

    public function register(RegistrationService $registration): void
    {
        $key = 'register:'.request()->ip();

        if (RateLimiter::tooManyAttempts($key, self::MAX_PER_HOUR)) {
            throw ValidationException::withMessages([
                'email' => 'Too many registration attempts. Please try again later.',
            ]);
        }

        if ($reason = $registration->blockedReason($this->email)) {
            RateLimiter::hit($key, 3600);
            throw ValidationException::withMessages(['email' => $reason['message']]);
        }

        $this->linkedin_url = (string) RegistrationService::normaliseLinkedin($this->linkedin_url);

        $data = $this->validate();
        RateLimiter::hit($key, 3600);

        [$user, $mailSent] = $registration->register($data);

        // Keep the email across page reloads until verification succeeds.
        session()->put('registered_email', $user->email);

        if (! $mailSent) {
            session()->flash('otp_mail_failed', true);
        }

        $this->redirect(route('auth.verify-otp'), navigate: true);
    }

    public function render()
    {
        return view('livewire.auth.register')
            ->layout('layouts.user-auth', ['title' => 'Create Account']);
    }
}
