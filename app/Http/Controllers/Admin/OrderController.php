<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Resources\Admin\OrderResource;
use App\Models\Order;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class OrderController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $orders = $this->vendorOrders()
            ->with(['user:id,name,email', 'orderItems', 'delivery'])
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->status))
            ->when($request->filled('fulfillment_status'), fn ($q) => $q->where('fulfillment_status', $request->fulfillment_status))
            ->latest()
            ->paginate(15);

        return OrderResource::collection($orders);
    }

    public function show(int $id): OrderResource
    {
        $order = $this->vendorOrders()
            ->with([
                'user:id,name,email,phone',
                'orderItems',
                'shop:id,shop_name',
                'delivery.events',
                'returns.items',
            ])
            ->findOrFail($id);

        $this->authorize('view', $order);

        return new OrderResource($order);
    }

    private function vendorOrders()
    {
        $query = Order::forShop();
        $admin = auth('admin')->user();

        if ($admin && $admin->isSuperAdmin()) {
            return $query;
        }

        return $query->where(function ($q) {
            $q->whereNull('checkout_group_id')
                ->orWhereHas('checkoutGroup', function ($groupQuery) {
                    $groupQuery->where('status', 'completed');
                });
        });
    }
}