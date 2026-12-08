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

    /** Only approved, email-verified users may use the desktop app. */
    public function isActive(): bool
    {
        return $this->status === 'approved' && $this->email_verified_at !== null;
    }

    /**
     * Revoke every API token (and its refresh token and device binding)
     * issued to this user. Used when an admin disables or deactivates them.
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
