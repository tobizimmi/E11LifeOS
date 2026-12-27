<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * The code that proves it is the member who sets up the protected areas. Sent at once, not queued:
 * the member is waiting for it.
 */
class VaultSetupCode extends Notification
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
            ->subject('🔐 '.__('Your code: :code', ['code' => $this->code]).' · '.config('app.name'))
            ->greeting(__('Your code: :code', ['code' => $this->code]))
            ->line(__('Enter it to set up your protected areas. It is valid for 15 minutes.'))
            ->line(__('If this was not you, someone knows your password: do not pass the code on and change your password right away.'));
    }
}
