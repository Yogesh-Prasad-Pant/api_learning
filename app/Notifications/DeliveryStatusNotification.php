<?php

namespace App\Notifications;

use App\Models\Delivery;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;


class DeliveryStatusNotification extends Notification implements ShouldQueue, ShouldBeEncrypted
{
    use Queueable;

    public function __construct(
        public Delivery $delivery,
        public ?string $otp = null
    ) {
        $this->afterCommit();
    }

    public function via(object $notifiable): array
    {
        return ['database', 'mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)
            ->subject('Delivery update - ' . $this->delivery->delivery_number)
            ->greeting('Hello ' . $notifiable->name . '!')
            ->line('Your delivery status is now: ' . str_replace('_', ' ', $this->delivery->status) . '.');

        if ($this->otp) {
            $mail->line('Your delivery verification code is: ' . $this->otp)
                ->line('Share this code with the delivery representative only when you receive your parcel.')
                ->line('This code expires in 30 minutes.');
        }

        return $mail;
    }

    public function toArray(object $notifiable): array
    {
        return [
            'delivery_id' => $this->delivery->id,
            'delivery_number' => $this->delivery->delivery_number,
            'order_id' => $this->delivery->order_id,
            'status' => $this->delivery->status,
            'message' => 'Delivery status changed to ' . $this->delivery->status . '.',
        ];
    }
}
