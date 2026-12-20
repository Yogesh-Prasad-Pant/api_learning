<?php

namespace App\Services;

use App\Models\Admin;
use App\Models\Review;
use App\Models\ReviewReport;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ReviewModerationService
{   
    public function __construct(
        private ReviewRatingService $ratingService
    ) {}
    /**
     * Approve, reject or hide a review.
     */
    public function updateReviewStatus(
        int $reviewId,
        string $status,
        Admin $actor,
        ?string $note = null
    ): Review {
        return DB::transaction(function () use (
            $reviewId,
            $status,
            $actor,
            $note
        ) {
            $review = Review::whereKey($reviewId)
                ->lockForUpdate()
                ->firstOrFail();

            if (!in_array($status, [
                Review::STATUS_APPROVED,
                Review::STATUS_REJECTED,
                Review::STATUS_HIDDEN,
            ], true)) {
                throw ValidationException::withMessages([
                    'status' => ['Invalid review moderation status.'],
                ]);
            }

            if ($review->status === $status) {
                throw ValidationException::withMessages([
                    'status' => ['The review already has this status.'],
                ]);
            }

            $review->update([
                'status' => $status,
                'moderated_by' => $actor->id,
                'moderation_note' => $note,
                'moderated_at' => now(),
            ]);

            $this->ratingService->recalculateForReview($review);
            return $review->fresh([
                'user',
                'shop',
                'product',
                'order',
                'orderItem',
                'moderator',
            ]);
        }, 3);
    }

    /**
     * Resolve a customer report.
     *
     * An optional review status allows the moderator to take
     * action against the reported review at the same time.
     */
    public function updateReport(
        int $reportId,
        string $status,
        Admin $actor,
        ?string $note = null,
        ?string $reviewStatus = null
    ): ReviewReport {
        return DB::transaction(function () use (
            $reportId,
            $status,
            $actor,
            $note,
            $reviewStatus
        ) {
            $report = ReviewReport::whereKey($reportId)
                ->lockForUpdate()
                ->firstOrFail();

            if (!in_array($status, [
                ReviewReport::STATUS_REVIEWED,
                ReviewReport::STATUS_DISMISSED,
            ], true)) {
                throw ValidationException::withMessages([
                    'status' => ['Invalid report status.'],
                ]);
            }

            if ($report->status !== ReviewReport::STATUS_PENDING) {
                throw ValidationException::withMessages([
                    'report' => [
                        'This report has already been resolved.',
                    ],
                ]);
            }

            if (
                $reviewStatus !== null &&
                !in_array($reviewStatus, [
                    Review::STATUS_APPROVED,
                    Review::STATUS_REJECTED,
                    Review::STATUS_HIDDEN,
                ], true)
            ) {
                throw ValidationException::withMessages([
                    'review_status' => [
                        'Invalid review moderation status.',
                    ],
                ]);
            }

            if ($reviewStatus !== null) {
                $review = Review::whereKey($report->review_id)
                    ->lockForUpdate()
                    ->firstOrFail();

                $review->update([
                    'status' => $reviewStatus,
                    'moderated_by' => $actor->id,
                    'moderation_note' => $note,
                    'moderated_at' => now(),
                ]);
            }

            $report->update([
                'status' => $status,
                'moderated_by' => $actor->id,
                'moderation_note' => $note,
                'moderated_at' => now(),
            ]);
            if ($reviewStatus !== null) {
                $this->ratingService->recalculateForReview($review);
            }
            return $report->fresh([
                'review.user',
                'review.shop',
                'review.product',
                'user',
                'moderator',
            ]);
        }, 3);
    }
}
