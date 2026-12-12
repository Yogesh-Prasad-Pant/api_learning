<?php

namespace App\Http\Controllers\Customer;

use App\Http\Controllers\Controller;
use App\Services\CheckoutPreparationService;
use App\Services\CheckoutReservationService;
use App\Services\OrderService;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use App\Models\Checkout;



class CheckoutController extends Controller
{
    public function preview( Request $request, CheckoutPreparationService $checkoutService): JsonResponse {
        $data = $checkoutService->preview($request);

        return response()->json([
            'success' => true,
            'message' => 'Checkout preview generated successfully.',
            'data' => $data,
        ]);
    }
    public function prepare(Request $request, CheckoutPreparationService $checkoutService): JsonResponse {
        $data = $checkoutService->prepare($request);

        return response()->json([
            'success' => true,
            'message' => 'Checkout prepared successfully.',
            'data' => $data,
        ]);
    }
    public function store(Request $request, CheckoutPreparationService $checkoutService): JsonResponse {
        $checkout = $checkoutService->createDraft($request);

        return response()->json([
            'success' => true,
            'message' => 'Checkout draft created successfully.',
            'data' => $checkout,
        ], 201);
    }
    public function show(Request $request, int $checkoutId): JsonResponse{
        $checkout = Checkout::query()
            ->where('user_id', $request->user()->id)
            ->with([
                'groups' => function ($query) {
                    $query->orderBy('id');
                },
                'groups.items',
                'groups.stockReservations',
                'groups.orders.orderItems',
            ])
            ->findOrFail($checkoutId);

        return response()->json([
            'success' => true,
            'message' => 'Checkout retrieved successfully.',
            'data' => $checkout,
        ]);
    }
    public function reserveCheckout(Request $request, int $checkoutId, CheckoutReservationService $reservationService): JsonResponse {
        $checkout = $reservationService->reserveCheckout(
            $request->user(),
            $checkoutId
        );

        return response()->json([
            'success' => true,
            'message' => 'Stock reserved successfully for the entire checkout.',
            'data' => $checkout,
        ]);
    }
    public function releaseCheckout(Request $request,int $checkoutId,CheckoutReservationService $reservationService): JsonResponse {
        $checkout = $reservationService->releaseCheckout(
            $request->user(),
            $checkoutId
        );

        return response()->json([
            'success' => true,
            'message' => 'Checkout reservations released successfully.',
            'data' => $checkout,
        ]);
    }
    public function placeGroup(Request $request, int $checkoutId, int $groupId, OrderService $orderService): JsonResponse {
        $checkout = Checkout::query()
            ->where('user_id', $request->user()->id)
            ->findOrFail($checkoutId);

        $checkout->groups()->findOrFail($groupId);

        $orders = $orderService->placeCheckoutGroup(
            $request->user(),
            $checkoutId,
            $groupId
        );

        return response()->json([
            'success' => true,
            'message' => 'Checkout group orders placed successfully.',
            'data' => $orders,
        ], 201);
    }



}
