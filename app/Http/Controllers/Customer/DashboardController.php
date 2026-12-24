<?php
namespace App\Http\Controllers\Customer;

use App\Http\Controllers\Controller;
use App\Models\Order;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DashboardController extends Controller
{
    /**
     * Get aggregate profile statistics and recent activity for the customer.
     * Route: GET /api/v1/customer/dashboard
     */
    
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();

        // Aggregate all order statistics in one database query.
        $orderStats = Order::query()
            ->where('user_id', $user->id)
            ->selectRaw("
                COUNT(*) AS total_orders,
                COALESCE(
                    SUM(
                        CASE
                            WHEN status IN ('pending', 'processing') THEN 1
                            ELSE 0
                        END
                    ),
                    0
                ) AS pending_orders,
                COALESCE(
                    SUM(
                        CASE WHEN status = 'delivered' THEN 1 ELSE 0 END
                    ),
                    0
                ) AS completed_orders,
                COALESCE(
                    SUM(
                        CASE
                            WHEN status = 'delivered' THEN total_price
                            ELSE 0
                        END
                    ),
                    0
                ) AS total_spent
            ")
            ->first();

        $recentOrders = Order::with([
            'items.shopProduct.product:id,name,catalog_image',
        ])
            ->where('user_id', $user->id)
            ->latest('id')
            ->take(5)
            ->get();

        return response()->json([
            'success' => true,
            'message' => 'Customer dashboard retrieved successfully.',
            'data' => [
                'user' => [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'phone' => $user->phone ?? null,
                    'avatar' => $user->avatar ?? null,
                    'joined_at' => $user->created_at->format('Y-m-d'),
                ],
                'stats' => [
                    'total_orders' => (int) $orderStats->total_orders,
                    'pending_orders' => (int) $orderStats->pending_orders,
                    'completed_orders' => (int) $orderStats->completed_orders,
                    'total_spent' => round((float) $orderStats->total_spent, 2),
                ],
                'recent_orders' => $recentOrders,
            ],
        ]);
    }


    /**
     * Get paginated customer order history with filters.
     * Route: GET /api/v1/customer/orders
     */
    
    public function orderHistory(Request $request): JsonResponse
    {
        $user = $request->user();

        $orders = Order::with([
            'shop:id,shop_name,slug,logo',
            'items.shopProduct.product:id,name,catalog_image',
        ])
            ->where('user_id', $user->id)
            ->when($request->filled('status'), function ($query) use ($request) {
                $query->where('status', $request->status);
            })
            ->latest('id')
            ->paginate($request->get('per_page', 10));

        return response()->json([
            'success' => true,
            'message' => 'Order history retrieved.',
            'data' => $orders,
        ]);
    }


    /**
     * Get single order details for tracking and invoice view.
     * Route: GET /api/v1/customer/orders/{order_number}
     */
    
    public function orderDetails(Request $request, string $orderNumber): JsonResponse
    {
        $user = $request->user();

        $order = Order::with([
            'shop:id,shop_name,slug,logo,contact_no,address',
            'items.shopProduct.product:id,name,catalog_image,unit',
        ])
            ->where('user_id', $user->id)
            ->where('order_number', $orderNumber)
            ->firstOrFail();

        return response()->json([
            'success' => true,
            'message' => 'Order details retrieved.',
            'data' => $order,
        ]);
    }

}