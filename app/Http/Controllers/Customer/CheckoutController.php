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
    public function show( Request $request, int $checkoutId): JsonResponse {
        $checkout = Checkout::query()
            ->where('user_id', $request->user()->id)
            ->with([
                'groups' => function ($query) {
                    $query->whereNotIn('status', ['cancelled', 'expired']);
                },
                'groups.items',
            ])
            ->findOrFail($checkoutId);

        return response()->json([
            'success' => true,
            'message' => 'Checkout retrieved successfully.',
            'data' => $checkout,
        ]);
    }
    public function reserveGroup(Request $request, int $checkoutId, int $groupId, CheckoutReservationService $reservationService): JsonResponse {
        $checkout = Checkout::query()
            ->where('user_id', $request->user()->id)
            ->findOrFail($checkoutId);

        $checkout->groups()->findOrFail($groupId);

        $group = $reservationService->reserve(
            $request->user(),
            $groupId
        );

        return response()->json([
            'success' => true,
            'message' => 'Stock reserved successfully.',
            'data' => $group,
        ]);
    }
    public function releaseGroup(Request $request, int $checkoutId, int $groupId, CheckoutReservationService $reservationService): JsonResponse {
        $checkout = Checkout::query()
            ->where('user_id', $request->user()->id)
            ->findOrFail($checkoutId);

        $checkout->groups()->findOrFail($groupId);

        $group = $reservationService->release(
            $request->user(),
            $groupId
        );

        return response()->json([
            'success' => true,
            'message' => 'Checkout group reservation released.',
            'data' => $group,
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
