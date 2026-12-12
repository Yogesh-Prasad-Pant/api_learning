<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class KhaltiService
{
    protected function client()
    {
        return Http::withToken(config('services.khalti.secret_key'))
            ->acceptJson()
            ->timeout(20);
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
                'response' => $response->body(),
            ]);

            throw new \RuntimeException('Unable to initiate Khalti payment.');
        }

        return $response->json();
    }

    public function lookup(string $pidx): array
    {
        $response = $this->client()->post(
            rtrim(config('services.khalti.base_url'), '/') . '/epayment/lookup/',
            ['pidx' => $pidx]
        );

        if (!$response->successful()) {
            Log::error('Khalti lookup failed', [
                'response' => $response->body(),
            ]);

            return [];
        }

        return $response->json() ?? [];
    }
}
