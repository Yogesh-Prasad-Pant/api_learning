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

        $preparation = $paymentService->prepareKhaltiInitiation(
            $payment->id
        );

        if ($preparation['state'] === 'ready') {
            return response()->json([
                'success' => true,
                'payment_id' => $payment->id,
                'payment_url' => $preparation['payment_url'],
                'pidx' => $preparation['pidx'],
            ]);
        }

        if ($preparation['state'] === 'in_progress') {
            return response()->json([
                'success' => false,
                'message' => 'Payment initiation is already in progress. Please wait.',
            ], 409);
        }

        if ($preparation['state'] !== 'initiate') {
            return response()->json([
                'success' => false,
                'message' => 'This payment attempt cannot be initiated again.',
            ], 409);
        }

        try {
            $result = $khalti->initiate($payment);

            if (empty($result['pidx']) || empty($result['payment_url'])) {
                throw new \RuntimeException(
                    'Khalti returned an incomplete initiation response.'
                );
            }

            $paymentService->storeKhaltiInitiation(
                $payment->id,
                $result
            );

            return response()->json([
                'success' => true,
                'payment_id' => $payment->id,
                'payment_url' => $result['payment_url'],
                'pidx' => $result['pidx'],
            ]);
        } catch (\Throwable $e) {
            Log::error('Khalti payment initiation requires reconciliation.', [
                'payment_id' => $payment->id,
                'message' => $e->getMessage(),
            ]);

            $paymentService->markKhaltiInitiationUncertain(
                $payment->id,
                $e->getMessage()
            );

            return response()->json([
                'success' => false,
                'message' => 'Khalti initiation could not be confirmed. This attempt requires reconciliation before retrying.',
            ], 502);
        }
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
            ($verified['pidx'] ?? null) !== $pidx ||
            !isset($verified['status'])
        ) {
            return response()->json([
                'message' => 'Khalti payment verification failed.',
            ], 422);
        }

        $gatewayStatus = strtolower(trim($verified['status']));

        if ($gatewayStatus === 'completed') {
            if (
                (int) ($verified['total_amount'] ?? 0) !==
                (int) round((float) $payment->amount * 100)
            ) {
                return response()->json([
                    'message' => 'Khalti payment amount does not match.',
                ], 422);
            }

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

        if ($gatewayStatus === 'expired') {
            $paymentService->markAttemptTerminal(
                $payment->id,
                'expired',
                $verified
            );
        } elseif (in_array($gatewayStatus, [
            'failed',
            'user canceled',
        ], true)) {
            $paymentService->markAttemptTerminal(
                $payment->id,
                'failed',
                $verified
            );
        }

        return response()->json([
            'success' => false,
            'message' => 'Khalti has not confirmed a successful payment.',
            'payment_status' => $gatewayStatus,
        ], 422);
    }
}
