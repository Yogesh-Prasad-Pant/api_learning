<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderReturn;
use App\Services\OrderFulfillmentService;
use App\Services\OrderReturnService;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;

class FulfillmentController extends Controller
{
    public function submitDecisions(
        Request $request,
        int $id,
        OrderFulfillmentService $service
    ): JsonResponse {
        $data = $request->validate([
            'items' => ['required', 'array', 'min:1'],
            'items.*.order_item_id' => ['required', 'integer', 'distinct'],
            'items.*.accepted_quantity' => ['required', 'integer', 'min:0'],
            'items.*.rejection_reason' => ['nullable', 'string', 'max:1000'],
        ]);

        $order = Order::forShop()->with('orderItems')->findOrFail($id);
        $this->authorize('update', $order);

        $order = $service->submitShopDecisions(
            $order,
            $data['items'],
            $request->user('admin')
        );

        return response()->json([
            'message' => 'Shop quantity decisions submitted.',
            'data' => $order,
        ]);
    }

    public function updateStage(
        Request $request,
        int $id,
        OrderFulfillmentService $service
    ): JsonResponse {
        $data = $request->validate([
            'status' => ['required', 'in:processing,packed,ready_for_pickup'],
        ]);

        $order = Order::forShop()->findOrFail($id);
        $this->authorize('update', $order);

        return response()->json([
            'message' => 'Fulfilment stage updated.',
            'data' => $service->updateShopStage(
                $order,
                $data['status'],
                $request->user('admin')
            ),
        ]);
    }

    public function requestCancellation(
        Request $request,
        int $id,
        int $itemId,
        OrderFulfillmentService $service
    ): JsonResponse {
        $data = $request->validate([
            'quantity' => ['required', 'integer', 'min:1'],
            'reason' => ['required', 'string', 'max:1000'],
        ]);

        $order = Order::forShop()->findOrFail($id);
        $this->authorize('update', $order);

        $item = OrderItem::where('order_id', $order->id)
            ->findOrFail($itemId);

        return response()->json([
            'message' => 'Shop cancellation request submitted for platform review.',
            'data' => $service->requestShopCancellation(
                $order,
                $item,
                $data['quantity'],
                $data['reason']
            ),
        ], 201);
    }

    public function decideCancellation(
        Request $request,
        int $id,
        int $itemId,
        OrderFulfillmentService $service
    ): JsonResponse {
        $data = $request->validate([
            'decision' => ['required', 'in:approved,rejected'],
            'note' => ['nullable', 'string', 'max:1000'],
        ]);

        $order = Order::findOrFail($id);
        $item = OrderItem::where('order_id', $order->id)->findOrFail($itemId);

        return response()->json([
            'message' => 'Shop cancellation request reviewed.',
            'data' => $service->decideShopCancellation(
                $order,
                $item,
                $data['decision'] === 'approved',
                $request->user('admin'),
                $data['note'] ?? null
            ),
        ]);
    }

    public function shopRespondToReturn(
        Request $request,
        int $id,
        int $returnId,
        OrderReturnService $service
    ): JsonResponse {
        $data = $request->validate([
            'response' => ['required', 'in:accept,dispute'],
            'note' => ['required', 'string', 'max:2000'],
        ]);

        $order = Order::forShop()->findOrFail($id);
        $this->authorize('update', $order);

        $return = OrderReturn::where('order_id', $order->id)->findOrFail($returnId);

        return response()->json([
            'message' => 'Shop response recorded.',
            'data' => $service->shopRespond(
                $return,
                $data['response'],
                $data['note']
            ),
        ]);
    }

    
    public function platformDecideReturn(
        Request $request,
        int $returnId,
        OrderReturnService $service
    ): JsonResponse {
        $data = $request->validate([
            'decision' => ['required', 'in:approved,rejected'],
            'note' => ['nullable', 'string', 'max:2000'],
            'responsibility' => [
                'required_if:decision,approved',
                'nullable',
                'in:shop,customer,platform,delivery_provider',
            ],
            'items' => [
                'required_if:decision,approved',
                'array',
                'min:1',
            ],
            'items.*.return_item_id' => [
                'required',
                'integer',
                'distinct',
            ],
            'items.*.approved_quantity' => [
                'required',
                'integer',
                'min:0',
            ],
        ]);

        $return = OrderReturn::findOrFail($returnId);

        return response()->json([
            'message' => 'Platform return decision recorded.',
            'data' => $service->platformDecide(
                $return,
                $data['decision'] === 'approved',
                $request->user('admin'),
                $data['note'] ?? null,
                $data['responsibility'] ?? null,
                $data['items'] ?? []
            ),
        ]);
    }


    public function markReturnCollected(
        int $returnId,
        OrderReturnService $service
    ): JsonResponse {
        return response()->json([
            'message' => 'Return collection recorded.',
            'data' => $service->markCollected(OrderReturn::findOrFail($returnId)),
        ]);
    }

    public function inspectReturn(
        Request $request,
        int $returnId,
        OrderReturnService $service
    ): JsonResponse {
        $data = $request->validate([
            'items' => ['required', 'array', 'min:1'],
            'items.*.return_item_id' => ['required', 'integer', 'distinct'],
            'items.*.received_quantity' => ['required', 'integer', 'min:0'],
            'items.*.condition' => ['required', 'in:resalable,damaged,incomplete'],
        ]);

        return response()->json([
            'message' => 'Return inspection completed and refund request recorded where applicable.',
            'data' => $service->inspect(
                OrderReturn::findOrFail($returnId),
                $data['items'],
                $request->user('admin')
            ),
        ]);
    }
}