<?php

namespace App\Notifications;

use App\Models\OrderReturn;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class OrderReturnStatusNotification extends Notification implements ShouldQueue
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
            ->subject('Return request update')
            ->greeting('Hello ' . $notifiable->name . '!')
            ->line('Your return request for order ' . $this->orderReturn->order?->order_number . ' is now ' . str_replace('_', ' ', $this->orderReturn->status) . '.')
            ->line($this->orderReturn->platform_note ?? 'Please check your order details for the latest information.');
    }

    public function toArray(object $notifiable): array
    {
        return [
            'return_id' => $this->orderReturn->id,
            'order_id' => $this->orderReturn->order_id,
            'status' => $this->orderReturn->status,
            'type' => 'order_return_status',
        ];
    }
}
