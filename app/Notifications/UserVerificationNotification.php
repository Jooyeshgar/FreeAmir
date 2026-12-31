<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\URL;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Throwable;

class UserVerificationNotification extends Notification
{
    public function __construct(private readonly string $otp) {}

    /**
     * Tell the user to check the address when the mail server permanently rejected it.
     */
    public static function failureMessage(Throwable $exception, string $fallback): string
    {
        if ($exception instanceof TransportExceptionInterface && in_array($exception->getCode(), [501, 550, 551, 553], true)) {
            return __('The mail server rejected the email address. Please check it and correct it if it is wrong.');
        }

        return $fallback;
    }

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject(__('Verify Your Account'))
            ->action(__('Verify Your Account'), $this->verificationUrl($notifiable))
            ->view('auth.verify-account', [
                'appName' => __(config('app.name')),
                'appUrl' => config('app.url'),
                'otp' => $this->otp,
                'expiresInMinutes' => config('app.verification_expire', 1),
            ]);
    }

    private function verificationUrl(object $notifiable): string
    {
        return URL::temporarySignedRoute(
            'verification.verify',
            now()->addMinutes(config('app.verification_expire', 1)),
            [
                'id' => $notifiable->getKey(),
                'hash' => sha1($notifiable->getEmailForVerification()),
            ],
        );
    }
}
