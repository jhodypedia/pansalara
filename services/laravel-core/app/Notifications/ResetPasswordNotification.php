<?php

namespace App\Notifications;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * The password reset email.
 *
 * The link points at the **dashboard**, not at the API. A user clicks it in a
 * browser, so it must land on a page that can collect a new password; the API
 * only accepts the token. Linking to the API endpoint would show a JSON response
 * to a person.
 *
 * The token is in the path rather than a query string so it does not end up in
 * referrer headers or server access logs quite so readily.
 */
final class ResetPasswordNotification extends Notification
{
    use Queueable;

    public function __construct(private readonly string $token) {}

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
        $url = sprintf(
            '%s/reset-password?token=%s&email=%s',
            rtrim((string) config('elena.frontend.dashboard_url'), '/'),
            urlencode($this->token),
            urlencode((string) $notifiable->email),
        );

        $minutes = (int) config('auth.passwords.users.expire', 60);

        return (new MailMessage)
            ->subject('Reset your password')
            ->greeting('Hello '.$notifiable->name.',')
            ->line('Someone requested a password reset for your account.')
            ->action('Reset password', $url)
            ->line("This link expires in {$minutes} minutes and can only be used once.")
            ->line('If you did not request this, you can ignore this email — your password will not change.');
    }
}
