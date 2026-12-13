<?php

namespace App\Notifications;

use App\Models\PayoutRequest;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class PayoutRequestedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public PayoutRequest $payoutRequest
    ) {}

    public function via(object $notifiable): array
    {
        return ['mail', 'database'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $shopName = $this->payoutRequest->shop?->shop_name
            ?? 'Unknown Shop';

        return (new MailMessage)
            ->subject("[{$shopName}] New Payout Request")
            ->greeting('Hello ' . $notifiable->name . '!')
            ->line('A new vendor payout request has been submitted.')
            ->line('Shop: ' . $shopName)
            ->line(
                'Requested Amount: Rs. ' .
                number_format((float) $this->payoutRequest->amount, 2)
            )
            ->line(
                'Payment Method: ' .
                $this->payoutRequest->payment_method
            )
            ->line('Please review this request in the super admin panel.');
    }

    public function toArray(object $notifiable): array
    {
        $shopName = $this->payoutRequest->shop?->shop_name
            ?? 'Unknown Shop';

        return [
            'payout_id' => $this->payoutRequest->id,
            'shop_id' => $this->payoutRequest->shop_id,
            'shop_name' => $shopName,
            'amount' => $this->payoutRequest->amount,
            'payment_method' => $this->payoutRequest->payment_method,
            'status' => $this->payoutRequest->status,
            'message' => "New payout request received from {$shopName}.",
        ];
    }
}
