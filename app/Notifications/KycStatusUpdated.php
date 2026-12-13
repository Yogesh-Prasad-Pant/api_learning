<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class KycStatusUpdated extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        protected string $status,
        protected ?string $notes = null
    ) {}

    public function via(object $notifiable): array
    {
        return ['mail', 'database'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $message = (new MailMessage)
            ->subject('KYC Verification Update')
            ->greeting('Hello ' . $notifiable->name . '!');

        if ($this->status === 'verified') {
            return $message
                ->line('Your KYC documents have been verified successfully.')
                ->line('Business authorization is managed separately by the platform.')
                ->action('Go to Dashboard', url('/admin/dashboard'));
        }

        if ($this->status === 'pending') {
            return $message
                ->line('Your KYC documents are pending review.')
                ->line('We will notify you when the review is completed.');
        }

        return $message
            ->error()
            ->line('Your KYC verification was rejected.')
            ->line('Reason: ' . ($this->notes ?? 'Please contact support.'))
            ->line('Please upload valid documents for another review.')
            ->action('Re-upload Documents', url('/admin/upload-kyc'));
    }

    public function toArray(object $notifiable): array
    {
        $messages = [
            'verified' => 'Your KYC documents have been verified successfully. Business authorization is managed separately.',
            'pending' => 'Your KYC documents are pending review.',
            'rejected' => 'Your KYC verification was rejected. Reason: ' .
                ($this->notes ?? 'Please contact support.'),
        ];

        return [
            'title' => 'KYC Status: ' . ucfirst($this->status),
            'status' => $this->status,
            'message' => $messages[$this->status]
                ?? 'Your KYC status has been updated.',
            'action_url' => $this->status === 'rejected'
                ? '/admin/upload-kyc'
                : '/admin/dashboard',
        ];
    }
}
