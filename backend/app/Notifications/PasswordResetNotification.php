<?php

namespace App\Notifications;

use App\Models\User;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * The password reset email, in the language saved on the account.
 *
 * The link opens the single-page app and carries the token in the URL fragment (after `#`), which browsers never send
 * to a server and never put in a Referer header. Nothing here is logged by the application.
 */
class PasswordResetNotification extends Notification
{
    public function __construct(private readonly string $token) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function url(User $user): string
    {
        return rtrim((string) config('auth.recovery.frontend_url'), '/').'/reset-password#token='.$this->token.'&email='.rawurlencode($user->email);
    }

    public function toMail(User $notifiable): MailMessage
    {
        $minutes = (int) config('auth.passwords.users.expire');
        $locale = $notifiable->appLocale()->value;
        $url = $this->url($notifiable);

        return (new MailMessage)
            ->subject(__('mail.reset.subject', [], $locale))
            ->greeting(__('mail.reset.greeting', ['name' => $notifiable->name], $locale))
            ->line(__('mail.reset.intro', [], $locale))
            ->action(__('mail.reset.action', [], $locale), $url)
            ->line(__('mail.reset.expiry', ['minutes' => $minutes], $locale))
            ->line(__('mail.reset.ignore', [], $locale))
            ->salutation(__('mail.reset.signoff', [], $locale));
    }
}
