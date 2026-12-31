<?php

namespace App\Models;

use App\Notifications\ResetPasswordNotification;
use App\Notifications\UserVerificationNotification;
use Illuminate\Auth\MustVerifyEmail as MustVerifyEmailTrait;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Hash;
use Lab404\Impersonate\Models\Impersonate;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Permission\Traits\HasRoles;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Throwable;

class User extends Authenticatable implements MustVerifyEmail
{
    use HasApiTokens, HasFactory, HasRoles, Impersonate, MustVerifyEmailTrait, Notifiable;

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var array<int, string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        'email_verification_otp',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'email_verified_at' => 'datetime',
        'password' => 'hashed',
        'email_verification_otp_expires_at' => 'datetime',
        'onboarding_dismissed_at' => 'datetime',
    ];

    public function hasDismissedOnboarding(): bool
    {
        return ! is_null($this->onboarding_dismissed_at);
    }

    /**
     * Determine if the user has verified their email address.
     */
    public function hasVerifiedEmail(): bool
    {
        return ! is_null($this->email_verified_at);
    }

    /**
     * Send the email verification notification.
     */
    public function sendEmailVerificationNotification(): void
    {
        $otp = (string) random_int(100000, 999999);

        $this->forceFill([
            'email_verification_otp' => Hash::make($otp),
            'email_verification_otp_expires_at' => now()->addMinutes(config('app.verification_expire', 1)),
        ])->save();

        // Temporary (4xx) SMTP failures are retried; anything else is left to the caller.
        retry(
            [1000, 3000],
            fn () => $this->notify(new UserVerificationNotification($otp)),
            when: fn (Throwable $exception) => $exception instanceof TransportExceptionInterface
                && $exception->getCode() >= 400 && $exception->getCode() < 500,
        );
    }

    /**
     * Send the password reset notification.
     */
    public function sendPasswordResetNotification(#[\SensitiveParameter] $token): void
    {
        $this->notify(new ResetPasswordNotification($token));
    }

    public function fiscalYears()
    {
        return $this->belongsToMany(FiscalYear::class);
    }

    public function employee(): HasOne
    {
        return $this->hasOne(Employee::class, 'user_id');
    }

    public function canImpersonate(): bool
    {
        return $this->can('users.impersonate') || $this->can('users.*');
    }

    public function canBeImpersonated(): bool
    {
        return $this->fiscalYears()->exists() && ! $this->can('access-super-admin-panel');
    }

    public function canImpersonateUser(User $user): bool
    {
        return $this->canImpersonate() && ! $this->is($user) && $user->canBeImpersonated();
    }
}
