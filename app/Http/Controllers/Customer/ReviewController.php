<?php

namespace App\Http\Controllers\Customer;

use App\Http\Controllers\Controller;
use App\Models\Review;
use App\Services\ReviewService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ReviewController extends Controller
{
    public function __construct(
        protected ReviewService $reviewService
    ) {}

    /**
     * Submit a shop review.
     */
    public function storeShopReview(
        Request $request,
        int $orderId
    ): JsonResponse {
        $validated = $request->validate([
            'rating' => 'required|integer|min:1|max:5',
            'title' => 'nullable|string|max:120',
            'body' => 'nullable|string|max:5000',
        ]);

        $review = $this->reviewService->submitShopReview(
            $request->user(),
            $orderId,
            $validated
        );

        return response()->json([
            'success' => true,
            'message' => 'Shop review submitted successfully and is awaiting moderation.',
            'data' => $review,
        ], 201);
    }

    /**
     * Submit a product review.
     */
    public function storeProductReview(
        Request $request,
        int $orderId,
        int $orderItemId
    ): JsonResponse {
        $validated = $request->validate([
            'rating' => 'required|integer|min:1|max:5',
            'title' => 'nullable|string|max:120',
            'body' => 'nullable|string|max:5000',
        ]);

        $review = $this->reviewService->submitProductReview(
            $request->user(),
            $orderId,
            $orderItemId,
            $validated
        );

        return response()->json([
            'success' => true,
            'message' => 'Product review submitted successfully and is awaiting moderation.',
            'data' => $review,
        ], 201);
    }

    /**
     * View reviews submitted by the authenticated customer.
     */
    public function mine(Request $request): JsonResponse
    {
        $reviews = Review::with([
            'shop:id,shop_name',
            'product:id,name',
            'order:id,order_number',
            'orderItem:id,product_name',
        ])
            ->withCount('likes')
            ->where('user_id', $request->user()->id)
            ->latest()
            ->paginate(15);

        return response()->json([
            'success' => true,
            'data' => $reviews,
        ]);
    }

    /**
     * Like an approved review.
     */
    public function like(
        Request $request,
        int $reviewId
    ): JsonResponse {
        $review = $this->reviewService->likeReview(
            $request->user(),
            $reviewId
        );

        return response()->json([
            'success' => true,
            'message' => 'Review liked successfully.',
            'data' => [
                'review_id' => $review->id,
                'likes_count' => $review->likes_count,
            ],
        ]);
    }

    /**
     * Unlike a review.
     */
    public function unlike(
        Request $request,
        int $reviewId
    ): JsonResponse {
        $review = $this->reviewService->unlikeReview(
            $request->user(),
            $reviewId
        );

        return response()->json([
            'success' => true,
            'message' => 'Review like removed successfully.',
            'data' => [
                'review_id' => $review->id,
                'likes_count' => $review->likes_count,
            ],
        ]);
    }

    /**
     * Report an approved review.
     */
    public function report(
        Request $request,
        int $reviewId
    ): JsonResponse {
        $validated = $request->validate([
            'reason' => 'required|string|max:100',
            'details' => 'nullable|string|max:2000',
        ]);

        $report = $this->reviewService->reportReview(
            $request->user(),
            $reviewId,
            $validated
        );

        return response()->json([
            'success' => true,
            'message' => 'Review reported successfully.',
            'data' => $report,
        ], 201);
    }
}
