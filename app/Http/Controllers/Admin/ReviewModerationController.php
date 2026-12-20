<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Review;
use App\Models\ReviewReport;
use App\Services\ReviewModerationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ReviewModerationController extends Controller
{
    public function __construct(
        protected ReviewModerationService $moderationService
    ) {}

    /**
     * View the review moderation queue.
     */
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'status' => 'nullable|in:pending,approved,rejected,hidden,all',
            'per_page' => 'nullable|integer|min:1|max:100',
        ]);

        $status = $validated['status'] ?? 'pending';

        $reviews = Review::with([
            'user:id,name,email',
            'shop',
            'product',
            'order',
            'orderItem',
            'moderator',
        ])
            ->withCount(['likes', 'reports'])
            ->when(
                $status !== 'all',
                fn ($query) => $query->where('status', $status)
            )
            ->latest()
            ->paginate($validated['per_page'] ?? 15);

        return response()->json([
            'success' => true,
            'message' => 'Review moderation queue retrieved successfully.',
            'data' => $reviews,
        ]);
    }

    /**
     * View a particular review.
     */
    public function show(int $reviewId): JsonResponse
    {
        $review = Review::with([
            'user',
            'shop',
            'product',
            'order.orderItems',
            'orderItem',
            'moderator',
            'reports.user',
            'likes.user',
        ])
            ->withCount(['likes', 'reports'])
            ->findOrFail($reviewId);

        return response()->json([
            'success' => true,
            'data' => $review,
        ]);
    }

    /**
     * Approve, reject or hide a review.
     */
    public function updateStatus(
        Request $request,
        int $reviewId
    ): JsonResponse {
        $validated = $request->validate([
            'status' => 'required|in:approved,rejected,hidden',
            'moderation_note' => 'nullable|string|max:2000',
        ]);

        $review = $this->moderationService->updateReviewStatus(
            $reviewId,
            $validated['status'],
            $request->user('admin'),
            $validated['moderation_note'] ?? null
        );

        return response()->json([
            'success' => true,
            'message' => 'Review moderation status updated successfully.',
            'data' => $review,
        ]);
    }

    /**
     * View customer reports.
     */
    public function reports(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'status' => 'nullable|in:pending,reviewed,dismissed,all',
            'per_page' => 'nullable|integer|min:1|max:100',
        ]);

        $status = $validated['status'] ?? 'pending';

        $reports = ReviewReport::with([
            'review.user',
            'review.shop',
            'review.product',
            'user',
            'moderator',
        ])
            ->when(
                $status !== 'all',
                fn ($query) => $query->where('status', $status)
            )
            ->latest()
            ->paginate($validated['per_page'] ?? 15);

        return response()->json([
            'success' => true,
            'message' => 'Review reports retrieved successfully.',
            'data' => $reports,
        ]);
    }

    /**
     * Resolve a report and optionally moderate its review.
     */
    public function updateReport(
        Request $request,
        int $reportId
    ): JsonResponse {
        $validated = $request->validate([
            'status' => 'required|in:reviewed,dismissed',
            'moderation_note' => 'nullable|string|max:2000',
            'review_status' => 'nullable|in:approved,rejected,hidden',
        ]);

        $report = $this->moderationService->updateReport(
            $reportId,
            $validated['status'],
            $request->user('admin'),
            $validated['moderation_note'] ?? null,
            $validated['review_status'] ?? null
        );

        return response()->json([
            'success' => true,
            'message' => 'Review report resolved successfully.',
            'data' => $report,
        ]);
    }
}
