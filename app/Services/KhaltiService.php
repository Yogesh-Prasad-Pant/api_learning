<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class KhaltiService
{
    protected function client()
    {
        $secretKey = config('services.khalti.secret_key');

        if (!$secretKey) {
            throw new RuntimeException('Khalti secret key is not configured.');
        }

        return Http::withHeaders([
            'Authorization' => 'Key ' . $secretKey,
            'Accept' => 'application/json',
        ])->timeout(20);
    }

    public function initiate($payment): array
    {
        $response = $this->client()->post(
            rtrim(config('services.khalti.base_url'), '/') . '/epayment/initiate/',
            [
                'return_url' => config('services.khalti.return_url'),
                'website_url' => config('services.khalti.website_url'),
                'amount' => (int) round((float) $payment->amount * 100),
                'purchase_order_id' => $payment->transaction_code,
                'purchase_order_name' => 'Nepal Hyperlocal Checkout',
            ]
        );

        if (!$response->successful()) {
            Log::error('Khalti initiation failed', [
                'http_status' => $response->status(),
                'response' => $response->body(),
            ]);

            throw new RuntimeException('Unable to initiate Khalti payment.');
        }

        return $response->json() ?? [];
    }

    public function lookup(string $pidx): array
    {
        $response = $this->client()->post(
            rtrim(config('services.khalti.base_url'), '/') . '/epayment/lookup/',
            ['pidx' => $pidx]
        );

        if (!$response->successful()) {
            Log::error('Khalti lookup failed', [
                'http_status' => $response->status(),
                'response' => $response->body(),
            ]);

            return [];
        }

        return $response->json() ?? [];
    }
}
