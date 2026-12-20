<?php

namespace App\Services;

use App\Models\Product;
use App\Models\Review;
use App\Models\Shop;

class ReviewRatingService
{
    /**
     * Recalculate the rating totals for the target(s) of a review.
     *
     * Shop-level reviews have a shop_id and no product_id.
     * Product reviews have a product_id.
     */
    public function recalculateForReview(Review $review): void
    {
        if ($review->shop_id && !$review->product_id) {
            $this->recalculateShop((int) $review->shop_id);
        }

        if ($review->product_id) {
            $this->recalculateProduct((int) $review->product_id);
        }
    }

    public function recalculateShop(int $shopId): void
    {
        $aggregate = Review::query()
            ->where('shop_id', $shopId)
            ->whereNull('product_id')
            ->where('status', 'approved')
            ->selectRaw('COUNT(*) as reviews_count, COALESCE(AVG(rating), 0) as average_rating')
            ->first();

        Shop::query()
            ->whereKey($shopId)
            ->update([
                'rating' => round((float) $aggregate->average_rating, 2),
                'reviews_count' => (int) $aggregate->reviews_count,
            ]);
    }

    public function recalculateProduct(int $productId): void
    {
        $aggregate = Review::query()
            ->where('product_id', $productId)
            ->where('status', 'approved')
            ->selectRaw('COUNT(*) as reviews_count, COALESCE(AVG(rating), 0) as average_rating')
            ->first();

        Product::query()
            ->whereKey($productId)
            ->update([
                'rating' => round((float) $aggregate->average_rating, 2),
                'reviews_count' => (int) $aggregate->reviews_count,
            ]);
    }
}
