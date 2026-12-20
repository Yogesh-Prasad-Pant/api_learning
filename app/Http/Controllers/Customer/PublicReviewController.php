<?php

namespace App\Http\Controllers\Customer;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\Review;
use App\Models\Shop;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PublicReviewController extends Controller
{
    /**
     * Public approved reviews for a shop.
     */
    public function shopReviews(Request $request, string $slug): JsonResponse
    {
        $filters = $request->validate([
            'per_page' => 'sometimes|integer|min:1|max:50',
        ]);

        $shop = Shop::query()
            ->where('slug', $slug)
            ->where('status', 'active')
            ->whereHas('owner', function ($query) {
                $query->where('status', 'active')
                    ->where('kyc_status', 'verified')
                    ->where('is_verified', true);
            })
            ->firstOrFail([
                'id',
                'shop_name',
                'slug',
                'rating',
                'reviews_count',
            ]);

        $reviews = Review::query()
            ->where('shop_id', $shop->id)
            ->whereNull('product_id')
            ->where('status', 'approved')
            ->with('user:id,name,avatar')
            ->latest()
            ->paginate($filters['per_page'] ?? 10);

        return response()->json([
            'success' => true,
            'message' => 'Shop reviews retrieved successfully.',
            'data' => [
                'shop' => $shop,
                'rating' => [
                    'average' => (float) $shop->rating,
                    'count' => (int) $shop->reviews_count,
                ],
                'reviews' => $reviews,
            ],
        ]);
    }

    /**
     * Public approved reviews for a product.
     */
    public function productReviews(Request $request, string $slug): JsonResponse
    {
        $filters = $request->validate([
            'per_page' => 'sometimes|integer|min:1|max:50',
        ]);

        $product = Product::query()
            ->where('slug', $slug)
            ->firstOrFail([
                'id',
                'name',
                'slug',
                'rating',
                'reviews_count',
            ]);

        $reviews = Review::query()
            ->where('product_id', $product->id)
            ->where('status', 'approved')
            ->with([
                'user:id,name,avatar',
                'shop:id,shop_name,slug',
            ])
            ->latest()
            ->paginate($filters['per_page'] ?? 10);

        return response()->json([
            'success' => true,
            'message' => 'Product reviews retrieved successfully.',
            'data' => [
                'product' => $product,
                'rating' => [
                    'average' => (float) $product->rating,
                    'count' => (int) $product->reviews_count,
                ],
                'reviews' => $reviews,
            ],
        ]);
    }
}
