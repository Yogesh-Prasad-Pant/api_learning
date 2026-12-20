<?php

namespace App\Services;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Review;
use App\Models\ReviewLike;
use App\Models\ReviewReport;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ReviewService
{
    /**
     * Submit a review for a successfully delivered shop order.
     */
    public function submitShopReview(
        User $customer,
        int $orderId,
        array $data
    ): Review {
        return DB::transaction(function () use (
            $customer,
            $orderId,
            $data
        ) {
            $order = Order::whereKey($orderId)
                ->where('user_id', $customer->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (
                $order->status !== 'delivered' ||
                !$order->delivered_at
            ) {
                throw ValidationException::withMessages([
                    'order' => [
                        'You can review a shop only after its order is successfully delivered.',
                    ],
                ]);
            }

            $alreadyReviewed = Review::where('user_id', $customer->id)
                ->where('order_id', $order->id)
                ->where('shop_id', $order->shop_id)
                ->exists();

            if ($alreadyReviewed) {
                throw ValidationException::withMessages([
                    'review' => [
                        'You have already reviewed this shop order.',
                    ],
                ]);
            }

            return Review::create([
                'user_id' => $customer->id,
                'shop_id' => $order->shop_id,
                'product_id' => null,
                'order_id' => $order->id,
                'order_item_id' => null,
                'rating' => $data['rating'],
                'title' => $data['title'] ?? null,
                'body' => $data['body'] ?? null,
                'status' => Review::STATUS_PENDING,
            ]);
        }, 3);
    }

    /**
     * Submit a review for an eligible delivered order item.
     */
    public function submitProductReview(
        User $customer,
        int $orderId,
        int $orderItemId,
        array $data
    ): Review {
        return DB::transaction(function () use (
            $customer,
            $orderId,
            $orderItemId,
            $data
        ) {
            $order = Order::whereKey($orderId)
                ->where('user_id', $customer->id)
                ->lockForUpdate()
                ->firstOrFail();

            $item = OrderItem::whereKey($orderItemId)
                ->where('order_id', $order->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (!$item->product_id) {
                throw ValidationException::withMessages([
                    'product' => [
                        'This order item is not linked to a product.',
                    ],
                ]);
            }

            $eligibleQuantity = (int) $item->delivered_quantity
                - (int) $item->returned_quantity;

            if ($eligibleQuantity < 1) {
                throw ValidationException::withMessages([
                    'order_item' => [
                        'You can review only quantities that were delivered and not returned.',
                    ],
                ]);
            }

            $alreadyReviewed = Review::where('user_id', $customer->id)
                ->where('order_item_id', $item->id)
                ->exists();

            if ($alreadyReviewed) {
                throw ValidationException::withMessages([
                    'review' => [
                        'You have already reviewed this purchased product item.',
                    ],
                ]);
            }

            return Review::create([
                'user_id' => $customer->id,
                'shop_id' => null,
                'product_id' => $item->product_id,
                'order_id' => $order->id,
                'order_item_id' => $item->id,
                'rating' => $data['rating'],
                'title' => $data['title'] ?? null,
                'body' => $data['body'] ?? null,
                'status' => Review::STATUS_PENDING,
            ]);
        }, 3);
    }

    /**
     * Like an approved review.
     */
    public function likeReview(
        User $customer,
        int $reviewId
    ): Review {
        $review = Review::where('status', Review::STATUS_APPROVED)
            ->findOrFail($reviewId);

        ReviewLike::firstOrCreate([
            'review_id' => $review->id,
            'user_id' => $customer->id,
        ]);

        return $review->loadCount('likes');
    }

    /**
     * Remove the customer's like from a review.
     */
    public function unlikeReview(
        User $customer,
        int $reviewId
    ): Review {
        $review = Review::findOrFail($reviewId);

        ReviewLike::where('review_id', $review->id)
            ->where('user_id', $customer->id)
            ->delete();

        return $review->loadCount('likes');
    }

    /**
     * Report an approved review.
     */
    public function reportReview(
        User $customer,
        int $reviewId,
        array $data
    ): ReviewReport {
        $review = Review::where('status', Review::STATUS_APPROVED)
            ->findOrFail($reviewId);

        $alreadyReported = ReviewReport::where(
            'review_id',
            $review->id
        )
            ->where('user_id', $customer->id)
            ->exists();

        if ($alreadyReported) {
            throw ValidationException::withMessages([
                'report' => [
                    'You have already reported this review.',
                ],
            ]);
        }

        return ReviewReport::create([
            'review_id' => $review->id,
            'user_id' => $customer->id,
            'reason' => $data['reason'],
            'details' => $data['details'] ?? null,
            'status' => ReviewReport::STATUS_PENDING,
        ]);
    }
}
