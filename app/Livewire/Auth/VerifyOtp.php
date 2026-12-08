<?php

namespace App\Livewire\Auth;

use App\Services\RegistrationService as Reg;
use Livewire\Attributes\Computed;
use Livewire\Component;

class VerifyOtp extends Component
{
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

    public function verify(Reg $registration): void
    {
        $this->validate(['otp' => ['required', 'digits:6']]);

        [$result] = $registration->verify($this->email, $this->otp);

        match ($result) {
            Reg::VERIFIED  => null,
            Reg::TOO_MANY  => $this->addError('otp', 'Too many incorrect codes. Please request a new code.'),
            Reg::EXPIRED   => $this->addError('otp', 'This code has expired. Please request a new one.'),
            default        => $this->addError('otp', 'Invalid code. Please check and try again.'),
        };

        if ($result !== Reg::VERIFIED) {
            return;
        }

        session()->forget('registered_email');
        $this->redirect(route('auth.verified'), navigate: true);
    }

    public function resend(Reg $registration): void
    {
        $this->otp       = '';
        $this->resent    = false;
        $this->mailError = null;

        [$result, $wait] = $registration->resend($this->email);

        match ($result) {
            Reg::SENT        => $this->resent = true,
            Reg::COOLDOWN    => $this->addError('otp', "Please wait {$wait} seconds before requesting another code."),
            Reg::TOO_MANY    => $this->addError('otp', 'Too many codes requested. Please try again later.'),
            Reg::MAIL_FAILED => $this->mailError = 'We could not send your code just now. Please try again in a minute.',
            default          => $this->redirect(route('register'), navigate: true),
        };
    }

    public function render()
    {
        return view('livewire.auth.verify-otp')
            ->layout('layouts.user-auth', ['title' => 'Verify Email']);
    }
}
