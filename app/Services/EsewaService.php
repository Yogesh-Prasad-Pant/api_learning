<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class EsewaService
{
    public function paymentPayload($payment): array
    {
        $amount = number_format((float) $payment->amount, 2, '.', '');
        $merchant = config('services.esewa.merchant_code');

        $signedFields = 'total_amount,transaction_uuid,product_code';

        $signatureMessage =
            "total_amount={$amount},transaction_uuid={$payment->transaction_code},product_code={$merchant}";

        $signature = base64_encode(hash_hmac(
            'sha256',
            $signatureMessage,
            config('services.esewa.secret_key'),
            true
        ));

        return [
            'amount' => $amount,
            'tax_amount' => '0',
            'total_amount' => $amount,
            'transaction_uuid' => $payment->transaction_code,
            'product_code' => $merchant,
            'product_service_charge' => '0',
            'product_delivery_charge' => '0',
            'success_url' => config('services.esewa.success_url'),
            'failure_url' => config('services.esewa.failure_url'),
            'signed_field_names' => $signedFields,
            'signature' => $signature,
            'payment_url' => rtrim(config('services.esewa.base_url'), '/') . '/api/epay/main/v2/form',
        ];
    }

    public function verifyResponseSignature(array $data): bool
    {
        if (
            empty($data['signature']) ||
            empty($data['signed_field_names'])
        ) {
            return false;
        }

        $fields = explode(',', $data['signed_field_names']);
        $parts = [];

        foreach ($fields as $field) {
            if (
                $field === 'signature' ||
                !array_key_exists($field, $data)
            ) {
                return false;
            }

            $parts[] = $field . '=' . $data[$field];
        }

        $expected = base64_encode(hash_hmac(
            'sha256',
            implode(',', $parts),
            config('services.esewa.secret_key'),
            true
        ));

        return hash_equals($expected, $data['signature']);
    }

    public function verifyTransaction(
        string $transactionUuid,
        float $amount
    ): array {
        try {
            $response = Http::acceptJson()
                ->timeout(20)
                ->get(config('services.esewa.status_url'), [
                    'product_code' => config('services.esewa.merchant_code'),
                    'total_amount' => number_format($amount, 2, '.', ''),
                    'transaction_uuid' => $transactionUuid,
                ]);

            if (!$response->successful()) {
                Log::error('eSewa status verification failed', [
                    'http_status' => $response->status(),
                    'response' => $response->body(),
                ]);

                return [];
            }

            return $response->json() ?? [];
        } catch (\Throwable $e) {
            Log::error('eSewa verification exception', [
                'message' => $e->getMessage(),
            ]);

            return [];
        }
    }

    public function amountMatches($gatewayAmount, float $expectedAmount): bool
    {
        if (!is_numeric(str_replace(',', '', (string) $gatewayAmount))) {
            return false;
        }

        return round(
            (float) str_replace(',', '', (string) $gatewayAmount),
            2
        ) === round($expectedAmount, 2);
    }
}
