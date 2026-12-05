<?php

namespace App\Notifications;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\URL;

/**
 * The email verification email.
 *
 * Verification is a *signed URL to the API*, not a dashboard page: verifying is a
 * server-side state change with no form to fill in, so the link can do the work
 * and show the result. The signature is the credential, which is why the route
 * does not require a session — a user can register on a laptop and verify from a
 * phone.
 */
final class VerifyEmailNotification extends Notification
{
    use Queueable;

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        /** @var User $notifiable */
        $url = URL::temporarySignedRoute(
            'api.v1.auth.verify-email',
            now()->addMinutes(60),
            ['id' => $notifiable->getKey(), 'hash' => sha1((string) $notifiable->email)],
        );

        return (new MailMessage)
            ->subject('Verify your email address')
            ->greeting('Welcome, '.$notifiable->name.'.')
            ->line('Confirm this address to finish setting up your account.')
            ->action('Verify email', $url)
            ->line('This link expires in 60 minutes. If you did not create an account, ignore this email.');
    }
}
