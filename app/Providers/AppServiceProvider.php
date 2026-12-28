<?php

namespace App\Providers;

use App\Mail\Transport\ZeptoMailTransport;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\ServiceProvider;
use Laravel\Passport\Passport;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        // Desktop-app tokens are issued directly via personal access tokens.
        // Give them a long lifetime so desktop sessions persist; they are
        // still revocable (logout) and device-bound (MAC binding).
        Passport::personalAccessTokensExpireIn(now()->addYear());

        // API login: 5 attempts a minute per email + IP, 20 a minute per IP.
        RateLimiter::for('api-login', function (Request $request) {
            $email = strtolower((string) $request->input('email'));

            return [
                Limit::perMinute(5)->by('api-login:'.$email.'|'.$request->ip()),
                Limit::perMinute(20)->by('api-login-ip:'.$request->ip()),
            ];
        });

        // API sign-up: 10 registrations an hour per IP.
        RateLimiter::for('api-register', function (Request $request) {
            return Limit::perHour(10)->by('api-register:'.$request->ip());
        });

        // OTP verify / resend: 10 a minute per IP (per-email limits live in RegistrationService).
        RateLimiter::for('api-otp', function (Request $request) {
            return Limit::perMinute(10)->by('api-otp:'.$request->ip());
        });

        // Forgot / reset password: 10 a minute and 30 an hour per IP
        // (per-email limits live in PasswordResetService).
        RateLimiter::for('api-password', function (Request $request) {
            return [
                Limit::perMinute(10)->by('api-password:'.$request->ip()),
                Limit::perHour(30)->by('api-password-hourly:'.$request->ip()),
            ];
        });

        // Background status checks: 30 a minute per token, 300 a minute per IP
        // (an office shares one IP). Separate from the 'api' limit below, so
        // polling never uses up the allowance for real calls.
        RateLimiter::for('api-status', function (Request $request) {
            return [
                Limit::perMinute(30)->by('api-status:'.hash('sha256', (string) $request->bearerToken()).'|'.$request->ip()),
                Limit::perMinute(300)->by('api-status-ip:'.$request->ip()),
            ];
        });

        // Authenticated API calls: 60 a minute per user.
        RateLimiter::for('api', function (Request $request) {
            return Limit::perMinute(60)->by($request->user()?->id ?: $request->ip());
        });

        Mail::extend('zepto', function () {
            return new ZeptoMailTransport(
                config('services.zepto.api_key')
            );
        });
    }
}
