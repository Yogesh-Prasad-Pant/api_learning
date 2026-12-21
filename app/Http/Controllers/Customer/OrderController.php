<?php

namespace App\Http\Controllers\Customer;

use App\Http\Controllers\Controller;
use App\Models\Order;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;

class OrderController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $orders = Order::with(['shop:id,shop_name,logo', 'orderItems', 'delivery.events'])
            ->where('user_id', $request->user()->id)
            ->latest()
            ->paginate(10);

        return response()->json([
            'success' => true,
            'data' => $orders,
        ]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $order = Order::with([
            'shop:id,shop_name,logo',
            'orderItems',
            'delivery.events',
            'delivery.attempts',
            'returns.items',
            'returns.photos',
        ])
            ->where('user_id', $request->user()->id)
            ->findOrFail($id);

        return response()->json([
            'success' => true,
            'data' => $order,
        ]);
    }
    public function resolveQuantityDecisions(Request $request, int $id, \App\Services\OrderFulfillmentService $service): JsonResponse {
        $data = $request->validate([
            'items' => ['required', 'array', 'min:1'],
            'items.*.order_item_id' => ['required', 'integer', 'distinct'],
            'items.*.decision' => ['required', 'in:approved,rejected'],
        ]);

        $order = Order::where('user_id', $request->user()->id)
            ->findOrFail($id);

        return response()->json([
            'message' => 'Your quantity decisions have been recorded.',
            'data' => $service->resolveCustomerDecisions($order, $data['items']),
        ]);
    }
}