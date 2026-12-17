<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\Checkout;
use App\Models\CheckoutGroup;
use App\Models\CheckoutGroupItem;
use App\Models\Product;
use App\Models\Shop;
use App\Models\ShopProduct;
use App\Models\StockReservation;
use App\Models\User;
use App\Services\CheckoutReservationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class CheckoutReservationTest extends TestCase
{
    use RefreshDatabase;

    private function customer(): User
    {
        return User::create([
            'name' => 'Reservation Customer',
            'email' => Str::uuid() . '@example.com',
            'password' => 'password',
            'status' => 'active',
        ]);
    }

    private function shopProduct(int $stock = 10): ShopProduct
    {
        $suffix = Str::uuid();

        $admin = Admin::forceCreate([
            'name' => 'Reservation Owner',
            'email' => $suffix . '@owner.test',
            'password' => 'password',
            'role' => 'admin',
            'status' => 'active',
            'kyc_status' => 'verified',
            'is_verified' => true,
        ]);

        $shop = Shop::forceCreate([
            'admin_id' => $admin->id,
            'shop_name' => 'Reservation Shop',
            'slug' => 'reservation-shop-' . $suffix,
            'status' => 'active',
            'accepted_payment_methods' => ['esewa', 'cod'],
        ]);

        $product = Product::create([
            'name' => 'Reservation Product',
            'slug' => 'reservation-product-' . $suffix,
        ]);

        return ShopProduct::forceCreate([
            'shop_id' => $shop->id,
            'product_id' => $product->id,
            'price' => 100,
            'stock' => $stock,
            'is_available' => true,
        ]);
    }

    private function createCheckout(
        User $user,
        ShopProduct $shopProduct,
        int $quantity = 1,
        string $paymentMethod = 'online'
    ): Checkout {
        $checkout = Checkout::create([
            'user_id' => $user->id,
            'customer_name' => $user->name,
            'customer_phone' => '9800000000',
            'shipping_address' => [
                'address_line_1' => 'Test Street',
                'city' => 'Kathmandu',
                'country' => 'Nepal',
            ],
            'status' => 'draft',
        ]);

        $group = $checkout->groups()->create([
            'payment_method' => $paymentMethod,
            'status' => 'pending',
            'subtotal' => 100 * $quantity,
            'shipping_cost' => 0,
            'discount_amount' => 0,
            'total_amount' => 100 * $quantity,
        ]);

        $group->items()->create([
            'shop_product_id' => $shopProduct->id,
            'quantity' => $quantity,
            'unit_price' => 100,
            'line_total' => 100 * $quantity,
        ]);

        return $checkout;
    }

    public function test_customer_can_reserve_stock_for_checkout(): void
    {
        $user = $this->customer();
        $shopProduct = $this->shopProduct(10);
        $checkout = $this->createCheckout($user, $shopProduct, 3);

        $response = $this->actingAs($user, 'sanctum')
            ->postJson("/customer/checkout/{$checkout->id}/reserve");

        $response->assertOk()
            ->assertJsonPath('success', true);

        $group = $checkout->groups()->firstOrFail();

        $this->assertDatabaseHas('checkout_groups', [
            'id' => $group->id,
            'status' => 'reserved',
        ]);

        $this->assertDatabaseHas('stock_reservations', [
            'checkout_group_id' => $group->id,
            'shop_product_id' => $shopProduct->id,
            'quantity' => 3,
            'status' => 'active',
        ]);

        $this->assertDatabaseHas('checkouts', [
            'id' => $checkout->id,
            'status' => 'reserved',
        ]);

        $reservation = StockReservation::firstOrFail();

        $this->assertTrue($reservation->expires_at->isFuture());
        $this->assertEqualsWithDelta(
            10,
            now()->diffInMinutes($reservation->expires_at),
            0.1
        );
    }

    public function test_repeating_reservation_does_not_create_duplicate_reservations(): void
    {
        $user = $this->customer();
        $shopProduct = $this->shopProduct(10);
        $checkout = $this->createCheckout($user, $shopProduct, 2);

        $this->actingAs($user, 'sanctum')
            ->postJson("/customer/checkout/{$checkout->id}/reserve")
            ->assertOk();

        $this->actingAs($user, 'sanctum')
            ->postJson("/customer/checkout/{$checkout->id}/reserve")
            ->assertOk();

        $this->assertDatabaseCount('stock_reservations', 1);

        $this->assertDatabaseHas('stock_reservations', [
            'checkout_group_id' => $checkout->groups()->first()->id,
            'quantity' => 2,
            'status' => 'active',
        ]);
    }

    public function test_customer_cannot_reserve_stock_beyond_remaining_inventory(): void
    {
        $firstCustomer = $this->customer();
        $secondCustomer = $this->customer();
        $shopProduct = $this->shopProduct(5);

        // Create both drafts before either customer reserves stock.
        $firstCheckout = $this->createCheckout(
            $firstCustomer,
            $shopProduct,
            4
        );

        $secondCheckout = $this->createCheckout(
            $secondCustomer,
            $shopProduct,
            2
        );

        $this->actingAs($firstCustomer, 'sanctum')
            ->postJson("/customer/checkout/{$firstCheckout->id}/reserve")
            ->assertOk();

        // Only one unit remains available.
        $this->actingAs($secondCustomer, 'sanctum')
            ->postJson("/customer/checkout/{$secondCheckout->id}/reserve")
            ->assertUnprocessable();

        $this->assertDatabaseCount('stock_reservations', 1);

        $this->assertDatabaseHas('checkout_groups', [
            'checkout_id' => $secondCheckout->id,
            'status' => 'pending',
        ]);
    }

    public function test_customer_can_release_reservations_and_retry_checkout(): void
    {
        $user = $this->customer();
        $shopProduct = $this->shopProduct(10);
        $checkout = $this->createCheckout($user, $shopProduct, 2);

        $this->actingAs($user, 'sanctum')
            ->postJson("/customer/checkout/{$checkout->id}/reserve")
            ->assertOk();

        $this->actingAs($user, 'sanctum')
            ->postJson("/customer/checkout/{$checkout->id}/release")
            ->assertOk();

        $this->assertDatabaseHas('stock_reservations', [
            'checkout_group_id' => $checkout->groups()->first()->id,
            'status' => 'released',
        ]);

        $this->assertDatabaseHas('checkout_groups', [
            'checkout_id' => $checkout->id,
            'status' => 'pending',
            'expires_at' => null,
        ]);

        // A released reservation can be retried.
        $this->actingAs($user, 'sanctum')
            ->postJson("/customer/checkout/{$checkout->id}/reserve")
            ->assertOk();

        $this->assertDatabaseCount('stock_reservations', 2);

        $this->assertDatabaseHas('stock_reservations', [
            'checkout_group_id' => $checkout->groups()->first()->id,
            'status' => 'active',
        ]);
    }

    public function test_customer_cannot_exceed_two_reservation_attempts_within_thirty_minutes(): void
    {
        $user = $this->customer();
        $shopProduct = $this->shopProduct(10);
        $checkout = $this->createCheckout($user, $shopProduct, 1);

        // First attempt.
        $this->actingAs($user, 'sanctum')
            ->postJson("/customer/checkout/{$checkout->id}/reserve")
            ->assertOk();

        $this->actingAs($user, 'sanctum')
            ->postJson("/customer/checkout/{$checkout->id}/release")
            ->assertOk();

        // Second attempt.
        $this->actingAs($user, 'sanctum')
            ->postJson("/customer/checkout/{$checkout->id}/reserve")
            ->assertOk();

        $this->actingAs($user, 'sanctum')
            ->postJson("/customer/checkout/{$checkout->id}/release")
            ->assertOk();

        // Third attempt must be rejected.
        $this->actingAs($user, 'sanctum')
            ->postJson("/customer/checkout/{$checkout->id}/reserve")
            ->assertUnprocessable();

        $this->assertDatabaseCount('stock_reservations', 2);
    }

    public function test_expired_reservations_are_released_by_expiration_service(): void
    {
        $user = $this->customer();
        $shopProduct = $this->shopProduct(10);
        $checkout = $this->createCheckout($user, $shopProduct, 2);

        $this->actingAs($user, 'sanctum')
            ->postJson("/customer/checkout/{$checkout->id}/reserve")
            ->assertOk();

        $group = $checkout->groups()->firstOrFail();

        // Move the reservation expiry into the past.
        $expiredAt = now()->subMinute();

        StockReservation::where('checkout_group_id', $group->id)
            ->update([
                'expires_at' => $expiredAt,
            ]);

        $group->update([
            'expires_at' => $expiredAt,
        ]);

        app(CheckoutReservationService::class)->expireDue();

        $this->assertDatabaseHas('stock_reservations', [
            'checkout_group_id' => $group->id,
            'status' => 'expired',
        ]);

        $this->assertDatabaseHas('checkout_groups', [
            'id' => $group->id,
            'status' => 'expired',
            'expires_at' => null,
        ]);

        $this->assertDatabaseHas('checkouts', [
            'id' => $checkout->id,
            'status' => 'draft',
        ]);
    }

    public function test_customer_cannot_reserve_another_customers_checkout(): void
    {
        $owner = $this->customer();
        $otherCustomer = $this->customer();
        $shopProduct = $this->shopProduct(10);
        $checkout = $this->createCheckout($owner, $shopProduct, 1);

        $this->actingAs($otherCustomer, 'sanctum')
            ->postJson("/customer/checkout/{$checkout->id}/reserve")
            ->assertNotFound();

        $this->assertDatabaseCount('stock_reservations', 0);
    }

    public function test_customer_cannot_manually_release_checkout_awaiting_online_payment(): void
    {
        $user = $this->customer();
        $shopProduct = $this->shopProduct(10);
        $checkout = $this->createCheckout($user, $shopProduct, 1);

        $this->actingAs($user, 'sanctum')
            ->postJson("/customer/checkout/{$checkout->id}/reserve")
            ->assertOk();

        $checkout->groups()->update([
            'status' => 'pending_payment',
        ]);

        $this->actingAs($user, 'sanctum')
            ->postJson("/customer/checkout/{$checkout->id}/release")
            ->assertUnprocessable();

        $this->assertDatabaseHas('stock_reservations', [
            'checkout_group_id' => $checkout->groups()->first()->id,
            'status' => 'active',
        ]);
    }
}

