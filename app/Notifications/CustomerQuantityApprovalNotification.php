<?php

namespace App\Notifications;

use App\Models\Order;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class CustomerQuantityApprovalNotification extends Notification
{
    use Queueable;

    public function __construct(
        public Order $order,
        public bool $reminder = false
    ) {}

    public function via(object $notifiable): array
    {
        return ['database', 'mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject($this->reminder ? 'Reminder: approve your order quantities' : 'Action required: order quantity changed')
            ->greeting('Hello ' . $notifiable->name . '!')
            ->line('The shop has accepted reduced quantities for one or more products in order ' . $this->order->order_number . '.')
            ->line('Please review each affected product line in your order details within 12 hours.')
            ->action('Review order', url('/customer/orders/' . $this->order->id))
            ->line('If you do not respond before the deadline, the affected accepted quantities will be cancelled automatically.');
    }

    public function toArray(object $notifiable): array
    {
        return [
            'order_id' => $this->order->id,
            'order_number' => $this->order->order_number,
            'type' => 'customer_quantity_approval',
            'reminder' => $this->reminder,
        ];
    }
}