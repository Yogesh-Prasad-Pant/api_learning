<?php

namespace App\Http\Controllers\Payment;

use App\Http\Controllers\Controller;
use App\Models\Payment;
use App\Services\CheckoutGroupPaymentService;
use App\Services\EsewaService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class EsewaPaymentController extends Controller
{
    public function initiate(
        Request $request,
        CheckoutGroupPaymentService $paymentService,
        EsewaService $esewa
    ) {
        $validated = $request->validate([
            'checkout_group_id' => ['required', 'integer'],
        ]);

        $payment = $paymentService->createPayment(
            $request->user(),
            (int) $validated['checkout_group_id'],
            'esewa'
        );

        return response()->json([
            'success' => true,
            'payment_id' => $payment->id,
            'payload' => $esewa->paymentPayload($payment),
        ]);
    }

    public function success(
        Request $request,
        EsewaService $esewa,
        CheckoutGroupPaymentService $paymentService
    ) {
        $encoded = $request->query('data');

        if (!$encoded) {
            return response()->json([
                'message' => 'Missing eSewa payment response.',
            ], 400);
        }

        $decoded = base64_decode($encoded, true);

        if ($decoded === false) {
            return response()->json([
                'message' => 'Invalid eSewa response encoding.',
            ], 422);
        }

        $data = json_decode($decoded, true);

        if (!is_array($data)) {
            return response()->json([
                'message' => 'Invalid eSewa response data.',
            ], 422);
        }

        if (!$esewa->verifyResponseSignature($data)) {
            return response()->json([
                'message' => 'Invalid eSewa response signature.',
            ], 422);
        }

        if (
            strtoupper($data['status'] ?? '') !== 'COMPLETE' ||
            ($data['product_code'] ?? null) !== config('services.esewa.merchant_code')
        ) {
            return response()->json([
                'message' => 'eSewa has not confirmed a successful payment.',
            ], 422);
        }

        $transactionUuid = $data['transaction_uuid'] ?? null;

        if (!$transactionUuid) {
            return response()->json([
                'message' => 'Missing eSewa transaction reference.',
            ], 422);
        }

        $payment = Payment::query()
            ->where('transaction_code', $transactionUuid)
            ->where('payment_method', 'esewa')
            ->first();

        if (!$payment) {
            return response()->json([
                'message' => 'Payment record not found.',
            ], 404);
        }

        if (!$esewa->amountMatches($data['total_amount'] ?? null, (float) $payment->amount)) {
            return response()->json([
                'message' => 'Payment amount does not match the checkout amount.',
            ], 422);
        }

        // Always verify the transaction directly with eSewa.
        $verified = $esewa->verifyTransaction(
            $payment->transaction_code,
            (float) $payment->amount
        );

        if (
            strtoupper($verified['status'] ?? '') !== 'COMPLETE' ||
            ($verified['product_code'] ?? null) !== config('services.esewa.merchant_code') ||
            ($verified['transaction_uuid'] ?? null) !== $payment->transaction_code ||
            !$esewa->amountMatches(
                $verified['total_amount'] ?? null,
                (float) $payment->amount
            )
        ) {
            Log::warning('eSewa transaction could not be verified', [
                'payment_id' => $payment->id,
                'verification_response' => $verified,
            ]);

            return response()->json([
                'message' => 'Payment could not be verified. The order has not been confirmed.',
            ], 422);
        }

        $gatewayReference = (string) ($verified['ref_id'] ?? '');

        if ($gatewayReference === '') {
            return response()->json([
                'message' => 'eSewa did not return a transaction reference.',
            ], 422);
        }

        $completed = $paymentService->completePayment(
            $payment->id,
            $gatewayReference,
            [
                'callback' => $data,
                'verification' => $verified,
            ]
        );

        if (!$completed) {
            return response()->json([
                'success' => false,
                'message' => 'Payment was received but requires reconciliation. The order has not been automatically confirmed.',
            ], 409);
        }

        return response()->json([
            'success' => true,
            'message' => 'Payment verified successfully.',
            'checkout_group_id' => $payment->checkout_group_id,
        ]);
    }

    public function failure(Request $request)
    {
        // Do not assume that a redirect to the failure URL proves
        // the gateway transaction failed. The customer may retry.
        Log::info('Customer returned from eSewa failure URL', [
            'query' => $request->query(),
        ]);

        return response()->json([
            'success' => false,
            'message' => 'Payment was not confirmed. You may retry while your reservation remains active.',
        ]);
    }
}
