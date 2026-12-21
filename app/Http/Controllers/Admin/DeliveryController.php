<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Delivery;
use App\Services\DeliveryService;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;

class DeliveryController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json([
            'data' => Delivery::with(['order.shop', 'events', 'attempts'])
                ->latest()
                ->paginate(20),
        ]);
    }

    public function show(int $id): JsonResponse
    {
        return response()->json([
            'data' => Delivery::with([
                'order.orderItems',
                'order.user',
                'events',
                'attempts',
                'assignedAdmin',
            ])->findOrFail($id),
        ]);
    }

    public function updateStatus(
        Request $request,
        int $id,
        DeliveryService $service
    ): JsonResponse {
        $data = $request->validate([
            'status' => ['required', 'in:assigned,picked_up,in_transit,out_for_delivery'],
        ]);

        return response()->json([
            'message' => 'Delivery status updated.',
            'data' => $service->updateStatus(
                Delivery::findOrFail($id),
                $data['status'],
                $request->user('admin')
            ),
        ]);
    }

    
    public function verifyOtp(
        Request $request,
        int $id,
        DeliveryService $service
    ): JsonResponse {
        $data = $request->validate([
            'otp' => ['required', 'digits:6'],

            'items' => ['required', 'array', 'min:1'],
            'items.*.order_item_id' => ['required', 'integer', 'distinct'],
            'items.*.delivered_quantity' => ['required', 'integer', 'min:0'],

            'items.*.failure_reason' => [
                'nullable',
                'string',
                'max:1000',
            ],

            'items.*.responsibility' => [
                'nullable',
                'in:shop,customer,platform,delivery_provider',
            ],
        ]);

        return response()->json([
            'message' => 'Delivery quantities recorded.',
            'data' => $service->verifyOtp(
                Delivery::findOrFail($id),
                $data['otp'],
                $data['items'],
                $request->user('admin')
            ),
        ]);
    }


    public function failedAttempt(
        Request $request,
        int $id,
        DeliveryService $service
    ): JsonResponse {
        $data = $request->validate([
            'reason' => ['required', 'string', 'max:1000'],
            'responsibility' => [
                'required',
                'in:shop,customer,platform,delivery_provider',
            ],
            'evidence' => ['nullable', 'image', 'max:5120'],
        ]);

        $path = $request->file('evidence')
            ?->store('delivery-evidence', 'public');

        try {
            return response()->json([
                'message' => 'Delivery attempt recorded.',
                'data' => $service->recordFailedAttempt(
                    Delivery::findOrFail($id),
                    $data['reason'],
                    $data['responsibility'],
                    $request->user('admin'),
                    $path
                ),
            ]);
        } catch (\Throwable $exception) {
            if ($path) {
                \Illuminate\Support\Facades\Storage::disk('public')
                    ->delete($path);
            }

            throw $exception;
        }
    }

    public function regenerateOtp(
        Request $request,
        int $id,
        DeliveryService $service
    ): JsonResponse {
        return response()->json([
            'message' => 'A new delivery OTP has been sent to the customer.',
            'data' => $service->regenerateOtp(
                Delivery::findOrFail($id),
                $request->user('admin')
            ),
        ]);
    }

    public function confirmReturnedToShop(
        Request $request,
        int $id,
        DeliveryService $service
    ): JsonResponse {
        return response()->json([
            'message' => 'Parcel return to shop confirmed.',
            'data' => $service->confirmReturnedToShop(
                Delivery::findOrFail($id),
                $request->user('admin')
            ),
        ]);
    }

}