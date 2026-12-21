<?php

namespace App\Notifications;

use App\Models\OrderReturn;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class OrderReturnRequestedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public OrderReturn $orderReturn)
    {
        $this->afterCommit();
    }

    public function via(object $notifiable): array
    {
        return ['database', 'mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('New customer return request')
            ->greeting('Hello ' . $notifiable->name . '!')
            ->line('A return request has been submitted for order ' . $this->orderReturn->order?->order_number . '.')
            ->line('Reason: ' . $this->orderReturn->reason)
            ->line('Please review and respond to this request.');
    }

    public function toArray(object $notifiable): array
    {
        return [
            'return_id' => $this->orderReturn->id,
            'order_id' => $this->orderReturn->order_id,
            'reason' => $this->orderReturn->reason,
            'status' => $this->orderReturn->status,
            'type' => 'order_return_requested',
        ];
    }
}
