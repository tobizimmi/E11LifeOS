<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * The code an administrator needs, besides the security key, for a protected action. Sent at once.
 */
class AdminCode extends Notification
{
    public function __construct(public string $code) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('🔐 '.__('Your administrator code: :code', ['code' => $this->code]).' · '.config('app.name'))
            ->greeting(__('Your administrator code: :code', ['code' => $this->code]))
            ->line(__('You need it together with your security key for protected actions. It is valid for 10 minutes.'))
            ->line(__('If this was not you, someone uses your administrator account: do not pass the code on and change your password right away.'));
    }
}
