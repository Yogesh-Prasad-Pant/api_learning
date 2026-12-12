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
            return response()->json(['message' => 'Missing eSewa response.'], 400);
        }

        $decoded = base64_decode($encoded, true);
        $data = $decoded ? json_decode($decoded, true) : null;

        if (!is_array($data) || !$esewa->verifyResponseSignature($data)) {
            return response()->json(['message' => 'Invalid eSewa response signature.'], 422);
        }

        $uuid = $data['transaction_uuid'] ?? null;

        $payment = Payment::where('transaction_code', $uuid)
            ->where('payment_method', 'esewa')
            ->first();

        if (!$payment) {
            return response()->json(['message' => 'Payment record not found.'], 404);
        }

        $verified = $esewa->verifyTransaction(
            $payment->transaction_code,
            (float) $payment->amount
        );

        if (
            strtoupper($verified['status'] ?? '') !== 'COMPLETE' ||
            round((float) ($verified['total_amount'] ?? 0), 2) !==
                round((float) $payment->amount, 2) ||
            ($verified['transaction_uuid'] ?? null) !== $payment->transaction_code
        ) {
            return response()->json(['message' => 'Payment verification failed.'], 422);
        }

        $reference = (string) (
            $verified['ref_id'] ??
            $verified['transaction_code'] ??
            $payment->transaction_code
        );

        $completed = $paymentService->completePayment(
            $payment->id,
            $reference,
            ['callback' => $data, 'verification' => $verified]
        );

        if (!$completed) {
            return response()->json([
                'success' => false,
                'message' => 'Payment received but requires reconciliation because the reservation is no longer valid.',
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
        Log::warning('eSewa payment cancelled or failed', $request->query());

        return response()->json([
            'success' => false,
            'message' => 'Payment was not completed. You may retry while your reservation is active.',
        ]);
    }
}
