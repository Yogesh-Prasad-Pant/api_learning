<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class CustomerPasswordResetCodeNotification extends Notification
{
    use Queueable;

    protected string $resetCode;

    public function __construct(string $resetCode)
    {
        $this->resetCode = $resetCode;
    }

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Your Password Reset Code')
            ->greeting('Hello!')
            ->line('We received a request to reset your customer account password.')
            ->line('Your password reset code is:')
            ->line('**' . $this->resetCode . '**')
            ->line('This code will expire in 15 minutes.')
            ->line('If you did not request a password reset, please ignore this email.')
            ->salutation('Regards, Nepal Hyperlocal Team');
    }
}
