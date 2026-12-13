<?php

namespace App\Http\Controllers\Customer;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\OrderReturn;
use App\Models\OrderReturnPhoto;
use App\Services\OrderReturnService;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use App\Notifications\OrderReturnRequestedNotification;
use Throwable;

class OrderReturnController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        return response()->json([
            'data' => OrderReturn::with(['items.orderItem', 'photos'])
                ->where('customer_id', $request->user()->id)
                ->latest()
                ->paginate(15),
        ]);
    }

    public function store(
        Request $request,
        int $orderId,
        OrderReturnService $service
    ): JsonResponse {
        $data = $request->validate([
            'reason' => ['required', 'in:damaged,incorrect,defective,change_of_mind'],
            'note' => ['nullable', 'string', 'max:2000'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.order_item_id' => ['required', 'integer'],
            'items.*.quantity' => ['required', 'integer', 'min:1'],
            'photos' => ['nullable', 'array', 'max:5'],
            'photos.*' => ['image', 'max:5120'],
        ]);

        $order = Order::where('user_id', $request->user()->id)
            ->findOrFail($orderId);

        $return = $service->request(
            $order,
            $request->user()->id,
            $data['reason'],
            $data['note'] ?? null,
            $data['items']
        );

        foreach ($request->file('photos', []) as $photo) {
           $storedPaths = [];

        try {
            foreach ($request->file('photos', []) as $photo) {
                $path = $photo->store('order-returns', 'public');

                if (!$path) {
                    throw new \RuntimeException('Return photo upload failed.');
                }

                $storedPaths[] = [
                    'path' => $path,
                    'mime_type' => $photo->getMimeType(),
                ];
            }

            DB::transaction(function () use (
                $return,
                $storedPaths,
                $request
            ) {
                foreach ($storedPaths as $photo) {
                    OrderReturnPhoto::create([
                        'order_return_id' => $return->id,
                        'uploaded_by_user_id' => $request->user()->id,
                        'path' => $photo['path'],
                        'mime_type' => $photo['mime_type'],
                    ]);
                }
            });
        } catch (Throwable $e) {
            Storage::disk('public')->delete(
                array_column($storedPaths, 'path')
            );

            $return->delete();

            throw $e;
        }

        $order->load('shop.owner');
        $order->shop?->owner?->notify(
            new OrderReturnRequestedNotification($return)
        );

        return response()->json([
            'message' => 'Return request submitted for review.',
            'data' => $return->fresh(['items.orderItem', 'photos']),
        ], 201);
    }
    
    public function show(Request $request, int $id): JsonResponse
    {
        return response()->json([
            'data' => OrderReturn::with(['items.orderItem', 'photos', 'order'])
                ->where('customer_id', $request->user()->id)
                ->findOrFail($id),
        ]);
    }
}