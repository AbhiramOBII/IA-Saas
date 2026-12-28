<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\PasswordResetController;
use App\Http\Controllers\Api\RegistrationController;
use App\Http\Controllers\Api\UsageController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes  (prefix: /api)
|--------------------------------------------------------------------------
|
| Desktop-app authentication via Laravel Passport personal access tokens.
|
|  POST   /api/auth/register     - Create an account, email a 6-digit code (throttled)
|  POST   /api/auth/verify-email - Confirm the code; with mac_address also signs in
|  POST   /api/auth/resend-otp   - Email a new code
|  POST   /api/auth/forgot-password - Email a 6-digit password reset code (throttled)
|  POST   /api/auth/reset-password  - Set a new password with the code; revokes all tokens
|  POST   /api/auth/login     - Exchange credentials for a device-bound token (throttled)
|  POST   /api/auth/refresh   - Rotate the current token       [auth:api]
|  POST   /api/auth/logout    - Revoke the current token        [auth:api]
|  GET    /api/auth/me        - Return authenticated user info  [auth:api]
|  GET    /api/auth/status    - Background check: is the account still active? (own throttle)
|
*/

Route::prefix('auth')->name('api.auth.')->group(function () {

    // Public endpoints: sign-up from the desktop app
    Route::post('/register', [RegistrationController::class, 'register'])
        ->middleware('throttle:api-register')
        ->name('register');
    Route::post('/verify-email', [RegistrationController::class, 'verifyEmail'])
        ->middleware('throttle:api-otp')
        ->name('verify-email');
    Route::post('/resend-otp', [RegistrationController::class, 'resendOtp'])
        ->middleware('throttle:api-otp')
        ->name('resend-otp');

    // Public endpoints: forgot password
    Route::post('/forgot-password', [PasswordResetController::class, 'forgot'])
        ->middleware('throttle:api-password')
        ->name('forgot-password');
    Route::post('/reset-password', [PasswordResetController::class, 'reset'])
        ->middleware('throttle:api-password')
        ->name('reset-password');

    // Public endpoint
    Route::post('/login', [AuthController::class, 'login'])
        ->middleware('throttle:api-login')
        ->name('login');

    // Background status check. It reads the bearer token itself instead of using
    // auth:api, because disabling an account revokes its tokens and the app would
    // otherwise only see a 401 without the reason.
    Route::get('/status', [AuthController::class, 'status'])
        ->middleware('throttle:api-status')
        ->name('status');

    // Protected endpoints - require valid Passport token, matching MAC address
    // and an account that is still active
    Route::middleware(['auth:api', 'verify.mac', 'active', 'throttle:api'])->group(function () {
        Route::post('/refresh', [AuthController::class, 'refresh'])->name('refresh');
        Route::post('/logout',  [AuthController::class, 'logout'])->name('logout');
        Route::get('/me',       [AuthController::class, 'me'])->name('me');
    });

});

/*
|--------------------------------------------------------------------------
| Usage tracking  (prefix: /api/usage)   [auth:api + verify.mac + active]
|--------------------------------------------------------------------------
|
|  POST   /api/usage/runs     - Push a batch of finished accelerator runs
|  GET    /api/usage/runs     - The user's run history (paginated)
|  GET    /api/usage/summary  - The user's totals per accelerator
|
*/

Route::prefix('usage')
    ->name('api.usage.')
    ->middleware(['auth:api', 'verify.mac', 'active', 'throttle:api'])
    ->group(function () {
        Route::post('/runs',   [UsageController::class, 'store'])->name('runs.store');
        Route::get('/runs',    [UsageController::class, 'index'])->name('runs.index');
        Route::get('/summary', [UsageController::class, 'summary'])->name('summary');
    });
