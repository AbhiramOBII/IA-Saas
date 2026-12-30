<?php

namespace App\Models;

use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Passport\HasApiTokens;

class User extends Authenticatable implements MustVerifyEmail
{
    use HasApiTokens, HasFactory, Notifiable;

    protected $fillable = [
        'name',
        'organization',
        'designation',
        'linkedin_url',
        'email',
        'password',
        'is_admin',
        'status',
        'email_verified_at',
    ];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password'          => 'hashed',
            'is_admin'          => 'boolean',
            'status'            => 'string',
        ];
    }

    public function acceleratorRuns(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(AcceleratorRun::class);
    }

    /** Statuses set by an admin that shut the account out: no sign-in, no re-registration. */
    public const BLOCKED_STATUSES = ['disabled', 'deactivated', 'rejected'];

    public function isBlocked(): bool
    {
        return in_array($this->status, self::BLOCKED_STATUSES, true);
    }

    /**
     * Status as shown in the admin panel. Admins can only deactivate now, so
     * older accounts still stored as "disabled" read as deactivated. The API
     * keeps reporting the stored status.
     */
    public function statusLabel(): string
    {
        return $this->status === 'disabled' ? 'deactivated' : $this->status;
    }

    /**
     * Why this account may not use the desktop app, or null if it may.
     *
     * @return array{code: string, message: string}|null
     */
    public function inactiveReason(): ?array
    {
        return match (true) {
            $this->isActive()               => null,
            $this->status === 'disabled'    => ['code' => 'account_disabled', 'message' => 'Your account has been temporarily disabled. Please contact support.'],
            $this->status === 'deactivated' => ['code' => 'account_deactivated', 'message' => 'Your account has been deactivated. Please contact support.'],
            $this->status === 'rejected'    => ['code' => 'account_rejected', 'message' => 'Your account has been deactivated. Please contact support.'],
            ! $this->email_verified_at      => ['code' => 'email_unverified', 'message' => 'Please verify your email address before signing in.'],
            default                         => ['code' => 'account_pending', 'message' => 'Your account is awaiting admin approval.'],
        };
    }

    /** Only approved, email-verified users may use the desktop app. */
    public function isActive(): bool
    {
        return $this->status === 'approved' && $this->email_verified_at !== null;
    }

    /**
     * Revoke every API token (and its refresh token and device binding)
     * issued to this user. Used when an admin deactivates them.
     */
    public function revokeAllTokens(): void
    {
        $tokens = $this->tokens()->where('revoked', false)->get();

        foreach ($tokens as $token) {
            optional($token->refreshToken)->revoke();
            $token->revoke();
        }

        TokenMacBinding::whereIn('token_id', $this->tokens()->pluck('id'))->delete();
    }
}
