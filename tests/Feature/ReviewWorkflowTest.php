<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\Checkout;
use App\Models\Order;
use App\Models\Product;
use App\Models\Shop;
use App\Models\ShopProduct;
use App\Models\User;
use App\Services\ReviewModerationService;
use App\Services\ReviewService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;
use Illuminate\Database\Eloquent\ModelNotFoundException;

class ReviewWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private function customer(): User
    {
        return User::create([
            'name' => 'Review Customer',
            'email' => Str::uuid() . '@example.com',
            'password' => 'password',
            'status' => 'active',
        ]);
    }

    private function actor(): Admin
    {
        return Admin::forceCreate([
            'name' => 'Review Admin',
            'email' => Str::uuid() . '@admin.test',
            'password' => 'password',
            'role' => 'super_admin',
            'status' => 'active',
            'kyc_status' => 'verified',
            'is_verified' => true,
        ]);
    }

    private function orderFixture(
        int $quantity = 2,
        int $deliveredQuantity = 2,
        int $returnedQuantity = 0,
        string $status = 'delivered'
    ): array {
        $user = $this->customer();
        $suffix = Str::uuid();

        $admin = Admin::forceCreate([
            'name' => 'Review Shop Admin',
            'email' => Str::uuid() . '@admin.test',
            'password' => 'password',
            'role' => 'admin',
            'status' => 'active',
            'kyc_status' => 'verified',
            'is_verified' => true,
        ]);

        $shop = Shop::forceCreate([
            'admin_id' => $admin->id,
            'shop_name' => 'Review Shop ' . $suffix,
            'slug' => 'review-shop-' . $suffix,
            'status' => 'active',
        ]);

        $product = Product::create([
            'name' => 'Review Product ' . $suffix,
            'slug' => 'review-product-' . $suffix,
        ]);

        $shopProduct = ShopProduct::forceCreate([
            'shop_id' => $shop->id,
            'product_id' => $product->id,
            'price' => 100,
            'stock' => 20,
            'is_available' => true,
        ]);

        $address = [
            'address_line_1' => 'Test Street',
            'city' => 'Kathmandu',
            'country' => 'Nepal',
        ];

        $checkout = Checkout::create([
            'user_id' => $user->id,
            'customer_name' => $user->name,
            'customer_phone' => '9800000000',
            'shipping_address' => $address,
            'billing_address' => $address,
            'status' => 'reserved',
        ]);

        $group = $checkout->groups()->create([
            'payment_method' => 'cod',
            'status' => 'confirmed',
            'subtotal' => $quantity * 100,
            'shipping_cost' => 0,
            'discount_amount' => 0,
            'total_amount' => $quantity * 100,
            'expires_at' => now()->addMinutes(10),
        ]);

        $order = Order::create([
            'checkout_group_id' => $group->id,
            'shop_id' => $shop->id,
            'user_id' => $user->id,
            'subtotal' => $quantity * 100,
            'delivery_charge' => 0,
            'discount_amount' => 0,
            'total_price' => $quantity * 100,
            'commission_rate' => 0,
            'commission_amount' => 0,
            'vendor_earning' => $quantity * 100,
            'status' => $status,
            'payment_status' => 'paid',
            'payment_method' => 'cod',
            'customer_name' => $user->name,
            'customer_phone' => '9800000000',
            'shipping_address' => $address,
            'billing_address' => $address,
            'delivered_at' => $status === 'delivered' ? now() : null,
        ]);

        $item = $order->orderItems()->create([
            'product_id' => $product->id,
            'shop_product_id' => $shopProduct->id,
            'product_name' => $product->name,
            'quantity' => $quantity,
            'accepted_quantity' => $quantity,
            'rejected_quantity' => 0,
            'delivered_quantity' => $deliveredQuantity,
            'returned_quantity' => $returnedQuantity,
            'status' => 'accepted',
            'customer_decision' => 'not_required',
            'fulfillment_status' => 'delivered',
            'unit_price' => 100,
            'total_item_price' => $quantity * 100,
        ]);

        return compact(
            'user',
            'admin',
            'shop',
            'product',
            'shopProduct',
            'checkout',
            'group',
            'order',
            'item'
        );
    }

    public function test_customer_can_submit_shop_review_after_delivery(): void
    {
        $data = $this->orderFixture();

        $review = app(ReviewService::class)->submitShopReview(
            $data['user'],
            $data['order']->id,
            [
                'rating' => 5,
                'title' => 'Excellent shop',
                'body' => 'Good service and quality.',
            ]
        );

        $this->assertSame($data['user']->id, $review->user_id);
        $this->assertSame($data['shop']->id, $review->shop_id);
        $this->assertNull($review->product_id);
        $this->assertSame('pending', $review->status);
        $this->assertSame(5, (int) $review->rating);
    }

    public function test_customer_cannot_submit_shop_review_before_delivery(): void
    {
        $data = $this->orderFixture(status: 'processing');

        $this->expectException(ValidationException::class);

        app(ReviewService::class)->submitShopReview(
            $data['user'],
            $data['order']->id,
            ['rating' => 5]
        );
    }

    public function test_customer_cannot_submit_duplicate_shop_review(): void
    {
        $data = $this->orderFixture();
        $service = app(ReviewService::class);

        $service->submitShopReview(
            $data['user'],
            $data['order']->id,
            ['rating' => 5]
        );

        $this->expectException(ValidationException::class);

        $service->submitShopReview(
            $data['user'],
            $data['order']->id,
            ['rating' => 4]
        );
    }

    public function test_customer_can_review_product_with_eligible_delivered_quantity(): void
    {
        $data = $this->orderFixture(
            quantity: 3,
            deliveredQuantity: 3,
            returnedQuantity: 1
        );

        $review = app(ReviewService::class)->submitProductReview(
            $data['user'],
            $data['order']->id,
            $data['item']->id,
            [
                'rating' => 4,
                'title' => 'Good product',
                'body' => 'The product was satisfactory.',
            ]
        );

        $this->assertSame($data['product']->id, $review->product_id);
        $this->assertNull($review->shop_id);
        $this->assertSame($data['item']->id, $review->order_item_id);
        $this->assertSame('pending', $review->status);
    }

    public function test_customer_cannot_review_product_without_eligible_quantity(): void
    {
        $data = $this->orderFixture(
            quantity: 2,
            deliveredQuantity: 2,
            returnedQuantity: 2
        );

        $this->expectException(ValidationException::class);

        app(ReviewService::class)->submitProductReview(
            $data['user'],
            $data['order']->id,
            $data['item']->id,
            ['rating' => 5]
        );
    }

    public function test_customer_cannot_submit_duplicate_product_review(): void
    {
        $data = $this->orderFixture();
        $service = app(ReviewService::class);

        $service->submitProductReview(
            $data['user'],
            $data['order']->id,
            $data['item']->id,
            ['rating' => 5]
        );

        $this->expectException(ValidationException::class);

        $service->submitProductReview(
            $data['user'],
            $data['order']->id,
            $data['item']->id,
            ['rating' => 4]
        );
    }

    public function test_customer_can_like_and_unlike_approved_review(): void
    {
        $data = $this->orderFixture();
        $service = app(ReviewService::class);

        $review = $service->submitShopReview(
            $data['user'],
            $data['order']->id,
            ['rating' => 5]
        );

        $review->update(['status' => 'approved']);

        $liked = $service->likeReview($data['user'], $review->id);

        $this->assertSame(1, $liked->likes_count);

        // Repeating the like must not create a duplicate.
        $liked = $service->likeReview($data['user'], $review->id);

        $this->assertSame(1, $liked->likes_count);

        $unliked = $service->unlikeReview($data['user'], $review->id);

        $this->assertSame(0, $unliked->likes_count);
        $this->assertDatabaseMissing('review_likes', [
            'review_id' => $review->id,
            'user_id' => $data['user']->id,
        ]);
    }

    public function test_customer_cannot_like_pending_review(): void
    {
        $data = $this->orderFixture();

        $review = app(ReviewService::class)->submitShopReview(
            $data['user'],
            $data['order']->id,
            ['rating' => 5]
        );

        $this->expectException(ModelNotFoundException::class);

        app(ReviewService::class)->likeReview($data['user'], $review->id);
    }

    public function test_customer_can_report_approved_review(): void
    {
        $data = $this->orderFixture();
        $service = app(ReviewService::class);

        $review = $service->submitShopReview(
            $data['user'],
            $data['order']->id,
            ['rating' => 5]
        );

        $review->update(['status' => 'approved']);

        $report = $service->reportReview(
            $data['user'],
            $review->id,
            [
                'reason' => 'inappropriate',
                'details' => 'Please review this content.',
            ]
        );

        $this->assertSame($review->id, $report->review_id);
        $this->assertSame($data['user']->id, $report->user_id);
        $this->assertSame('pending', $report->status);
    }

    public function test_customer_cannot_report_pending_review(): void
    {
        $data = $this->orderFixture();

        $review = app(ReviewService::class)->submitShopReview(
            $data['user'],
            $data['order']->id,
            ['rating' => 5]
        );

        $this->expectException(ModelNotFoundException::class);

        app(ReviewService::class)->reportReview(
            $data['user'],
            $review->id,
            ['reason' => 'inappropriate']
        );
    }

    public function test_customer_cannot_report_same_review_twice(): void
    {
        $data = $this->orderFixture();
        $service = app(ReviewService::class);

        $review = $service->submitShopReview(
            $data['user'],
            $data['order']->id,
            ['rating' => 5]
        );

        $review->update(['status' => 'approved']);

        $service->reportReview(
            $data['user'],
            $review->id,
            ['reason' => 'inappropriate']
        );

        $this->expectException(ValidationException::class);

        $service->reportReview(
            $data['user'],
            $review->id,
            ['reason' => 'duplicate report']
        );
    }

    public function test_approving_shop_review_updates_shop_rating(): void
    {
        $data = $this->orderFixture();

        $review = app(ReviewService::class)->submitShopReview(
            $data['user'],
            $data['order']->id,
            ['rating' => 5]
        );

        app(ReviewModerationService::class)->updateReviewStatus(
            $review->id,
            'approved',
            $data['admin'],
            'Approved'
        );

        $data['shop']->refresh();

        $this->assertEquals(5.00, (float) $data['shop']->rating);
        $this->assertSame(1, (int) $data['shop']->reviews_count);
    }

    public function test_rejecting_approved_shop_review_removes_it_from_aggregate(): void
    {
        $data = $this->orderFixture();

        $review = app(ReviewService::class)->submitShopReview(
            $data['user'],
            $data['order']->id,
            ['rating' => 4]
        );

        $moderation = app(ReviewModerationService::class);

        $moderation->updateReviewStatus(
            $review->id,
            'approved',
            $data['admin']
        );

        $moderation->updateReviewStatus(
            $review->id,
            'rejected',
            $data['admin'],
            'Rejected'
        );

        $data['shop']->refresh();

        $this->assertEquals(0, (float) $data['shop']->rating);
        $this->assertSame(0, (int) $data['shop']->reviews_count);
    }

    public function test_approving_product_review_updates_product_rating(): void
    {
        $data = $this->orderFixture();

        $review = app(ReviewService::class)->submitProductReview(
            $data['user'],
            $data['order']->id,
            $data['item']->id,
            ['rating' => 4]
        );

        app(ReviewModerationService::class)->updateReviewStatus(
            $review->id,
            'approved',
            $data['admin']
        );

        $data['product']->refresh();

        $this->assertEquals(4.00, (float) $data['product']->rating);
        $this->assertSame(1, (int) $data['product']->reviews_count);
    }

    public function test_report_can_be_resolved_without_changing_review_status(): void
    {
        $data = $this->orderFixture();
        $reviewService = app(ReviewService::class);

        $review = $reviewService->submitShopReview(
            $data['user'],
            $data['order']->id,
            ['rating' => 5]
        );

        app(ReviewModerationService::class)->updateReviewStatus(
            $review->id,
            'approved',
            $data['admin']
        );

        $report = $reviewService->reportReview(
            $data['user'],
            $review->id,
            ['reason' => 'inappropriate']
        );

        $updatedReport = app(ReviewModerationService::class)->updateReport(
            $report->id,
            'reviewed',
            $data['admin'],
            'Reviewed; no action required.'
        );

        $this->assertSame('reviewed', $updatedReport->status);
        $this->assertSame('approved', $review->fresh()->status);

        $data['shop']->refresh();

        $this->assertSame(1, (int) $data['shop']->reviews_count);
        $this->assertEquals(5.00, (float) $data['shop']->rating);
    }

    public function test_report_moderation_can_change_review_status_and_recalculate_rating(): void
    {
        $data = $this->orderFixture();
        $reviewService = app(ReviewService::class);

        $review = $reviewService->submitShopReview(
            $data['user'],
            $data['order']->id,
            ['rating' => 5]
        );

        app(ReviewModerationService::class)->updateReviewStatus(
            $review->id,
            'approved',
            $data['admin']
        );

        $report = $reviewService->reportReview(
            $data['user'],
            $review->id,
            ['reason' => 'inappropriate']
        );

        app(ReviewModerationService::class)->updateReport(
            $report->id,
            'reviewed',
            $data['admin'],
            'Review hidden after investigation.',
            'hidden'
        );

        $this->assertSame('hidden', $review->fresh()->status);

        $data['shop']->refresh();

        $this->assertSame(0, (int) $data['shop']->reviews_count);
        $this->assertEquals(0, (float) $data['shop']->rating);
    }
}
