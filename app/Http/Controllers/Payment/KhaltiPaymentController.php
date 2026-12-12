<?php

namespace App\Http\Controllers\Payment;

use App\Http\Controllers\Controller;
use App\Models\Payment;
use App\Services\CheckoutGroupPaymentService;
use App\Services\KhaltiService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class KhaltiPaymentController extends Controller
{
    public function initiate(
        Request $request,
        CheckoutGroupPaymentService $paymentService,
        KhaltiService $khalti
    ) {
        $validated = $request->validate([
            'checkout_group_id' => ['required', 'integer'],
        ]);

        $payment = $paymentService->createPayment(
            $request->user(),
            (int) $validated['checkout_group_id'],
            'khalti'
        );

        try {
            $result = $khalti->initiate($payment);
        } catch (\Throwable $e) {
            Log::error('Khalti payment initiation exception', [
                'payment_id' => $payment->id,
                'message' => $e->getMessage(),
            ]);

            return response()->json([
                'message' => 'Unable to initiate Khalti payment.',
            ], 502);
        }

        if (empty($result['pidx']) || empty($result['payment_url'])) {
            return response()->json([
                'message' => 'Khalti did not return a valid payment URL.',
            ], 502);
        }

        $payment->update([
            'gateway_reference' => $result['pidx'],
            'raw_response' => $result,
        ]);

        return response()->json([
            'success' => true,
            'payment_id' => $payment->id,
            'payment_url' => $result['payment_url'],
            'pidx' => $result['pidx'],
        ]);
    }

    public function callback(
        Request $request,
        KhaltiService $khalti,
        CheckoutGroupPaymentService $paymentService
    ) {
        $pidx = $request->query('pidx');

        if (!$pidx) {
            return response()->json([
                'message' => 'Missing Khalti payment reference.',
            ], 400);
        }

        $payment = Payment::query()
            ->where('gateway_reference', $pidx)
            ->where('payment_method', 'khalti')
            ->first();

        if (!$payment) {
            return response()->json([
                'message' => 'Payment record not found.',
            ], 404);
        }

        $verified = $khalti->lookup($pidx);

        if (
            ($verified['status'] ?? '') !== 'Completed' ||
            ($verified['pidx'] ?? null) !== $pidx ||
            (int) ($verified['total_amount'] ?? 0) !==
                (int) round((float) $payment->amount * 100)
        ) {
            return response()->json([
                'message' => 'Khalti payment verification failed.',
            ], 422);
        }

        // Keep pidx as the stable gateway reference so repeated callbacks
        // can still locate the same payment attempt.
        $completed = $paymentService->completePayment(
            $payment->id,
            $pidx,
            $verified
        );

        if (!$completed) {
            return response()->json([
                'success' => false,
                'message' => 'Payment was received but requires reconciliation. The order has not been automatically confirmed.',
            ], 409);
        }

        return response()->json([
            'success' => true,
            'message' => 'Khalti payment verified successfully.',
            'checkout_group_id' => $payment->checkout_group_id,
        ]);
    }
}
