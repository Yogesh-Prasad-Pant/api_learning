<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\Checkout;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\PaymentRefund;
use App\Models\Product;
use App\Models\Shop;
use App\Models\ShopProduct;
use App\Models\User;
use App\Notifications\DeliveryStatusNotification;
use App\Services\DeliveryService;
use App\Services\OrderReturnService;
use App\Services\OrderSettlementService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Tests\TestCase;

class OrderLifecycleIntegrationTest extends TestCase
{
    use RefreshDatabase;

    private function customer(): User
    {
        return User::create([
            'name' => 'Lifecycle Customer',
            'email' => Str::uuid() . '@example.com',
            'password' => 'password',
            'status' => 'active',
        ]);
    }

    private function actor(): Admin
    {
        return Admin::forceCreate([
            'name' => 'Lifecycle Admin',
            'email' => Str::uuid() . '@admin.test',
            'password' => 'password',
            'role' => 'admin',
            'status' => 'active',
            'kyc_status' => 'verified',
            'is_verified' => true,
        ]);
    }

    private function shopProduct(int $stock = 20): array
    {
        $suffix = Str::uuid();

        $admin = $this->actor();

        $shop = Shop::forceCreate([
            'admin_id' => $admin->id,
            'shop_name' => 'Lifecycle Shop ' . $suffix,
            'slug' => 'lifecycle-shop-' . $suffix,
            'status' => 'active',
        ]);

        $product = Product::create([
            'name' => 'Lifecycle Product ' . $suffix,
            'slug' => 'lifecycle-product-' . $suffix,
        ]);

        $shopProduct = ShopProduct::forceCreate([
            'shop_id' => $shop->id,
            'product_id' => $product->id,
            'price' => 100,
            'stock' => $stock,
            'is_available' => true,
        ]);

        return compact('admin', 'shop', 'product', 'shopProduct');
    }

    private function orderFixture(
        string $paymentMethod = 'cod',
        int $quantity = 1,
        float $unitPrice = 100
    ): array {
        $user = $this->customer();
        $fixture = $this->shopProduct();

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
            'payment_method' => $paymentMethod,
            'status' => 'confirmed',
            'subtotal' => $quantity * $unitPrice,
            'shipping_cost' => 0,
            'discount_amount' => 0,
            'total_amount' => $quantity * $unitPrice,
            'expires_at' => now()->addMinutes(10),
        ]);

        $order = Order::create([
            'checkout_group_id' => $group->id,
            'shop_id' => $fixture['shop']->id,
            'user_id' => $user->id,
            'subtotal' => $quantity * $unitPrice,
            'delivery_charge' => 0,
            'discount_amount' => 0,
            'total_price' => $quantity * $unitPrice,
            'commission_rate' => 0,
            'commission_amount' => 0,
            'vendor_earning' => $quantity * $unitPrice,
            'status' => 'processing',
            'payment_status' => 'unpaid',
            'payment_method' => $paymentMethod,
            'customer_name' => $user->name,
            'customer_phone' => '9800000000',
            'shipping_address' => $address,
            'billing_address' => $address,
        ]);

        $item = $order->orderItems()->create([
            'product_id' => $fixture['product']->id,
            'shop_product_id' => $fixture['shopProduct']->id,
            'product_name' => $fixture['product']->name,
            'quantity' => $quantity,
            'accepted_quantity' => $quantity,
            'rejected_quantity' => 0,
            'status' => 'accepted',
            'customer_decision' => 'not_required',
            'fulfillment_status' => 'accepted',
            'unit_price' => $unitPrice,
            'total_item_price' => $quantity * $unitPrice,
        ]);

        return compact(
            'user',
            'fixture',
            'checkout',
            'group',
            'order',
            'item'
        );
    }

    private function createSuccessfulOnlinePayment(array $data): Payment
    {
        $payment = Payment::create([
            'checkout_group_id' => $data['group']->id,
            'payment_method' => 'esewa',
            'transaction_code' => 'ESEWA-' . Str::uuid(),
            'gateway_reference' => 'REF-' . Str::uuid(),
            'amount' => $data['order']->total_price,
            'status' => 'successful',
        ]);

        PaymentAllocation::create([
            'payment_id' => $payment->id,
            'order_id' => $data['order']->id,
            'amount' => $data['order']->total_price,
        ]);

        $data['order']->update([
            'payment_status' => 'paid',
        ]);

        return $payment;
    }

    public function test_successful_cod_delivery_records_collection_and_settles_vendor_once(): void
    {
        Notification::fake();

        $data = $this->orderFixture('cod', 1, 100);
        $actor = $data['fixture']['admin'];

        $deliveryService = app(DeliveryService::class);

        $delivery = $deliveryService->createForOrder(
            $data['order'],
            $actor
        );

        $delivery = $deliveryService->updateStatus(
            $delivery,
            'assigned',
            $actor
        );

        $delivery = $deliveryService->updateStatus(
            $delivery,
            'picked_up',
            $actor
        );

        $delivery = $deliveryService->updateStatus(
            $delivery,
            'in_transit',
            $actor
        );

        $delivery = $deliveryService->updateStatus(
            $delivery,
            'out_for_delivery',
            $actor
        );
        $notification = Notification::sent(
            $delivery->order->user,
            DeliveryStatusNotification::class
        )->first(function ($notification) {
            return ! empty($notification->otp);
        });

        $this->assertNotNull($notification);
        $this->assertNotNull($notification->otp);

        $deliveryService->verifyOtp(
            $delivery,
            $notification->otp,
            [
                [
                    'order_item_id' => $data['item']->id,
                    'delivered_quantity' => 1,
                ],
            ],
            $actor
        );

        $data['order']->refresh();
        $data['fixture']['shop']->refresh();

        $this->assertSame('delivered', $data['order']->status);
        $this->assertSame('paid', $data['order']->payment_status);
        $this->assertTrue((bool) $data['order']->is_credited);
        $this->assertEquals(100, (float) $data['fixture']['shop']->balance);

        $this->assertDatabaseHas('payments', [
            'order_id' => $data['order']->id,
            'payment_method' => 'cod',
            'status' => 'successful',
            'amount' => 100,
        ]);

        // Calling settlement again must not credit the vendor twice.
        app(OrderSettlementService::class)->settleOrder(
            $data['order']->fresh()
        );

        $data['fixture']['shop']->refresh();

        $this->assertEquals(100, (float) $data['fixture']['shop']->balance);
    }

    public function test_two_failed_delivery_attempts_create_delivery_failure_return_without_cod_refund(): void
    {
        $data = $this->orderFixture('cod', 2, 100);
        $actor = $data['fixture']['admin'];

        $deliveryService = app(DeliveryService::class);

        $delivery = $deliveryService->createForOrder(
            $data['order'],
            $actor
        );

        $delivery->update([
            'status' => 'out_for_delivery',
        ]);

        $deliveryService->recordFailedAttempt(
            $delivery,
            'Customer unavailable',
            'customer',
            $actor
        );

        $delivery->refresh();

        $this->assertSame('out_for_delivery', $delivery->status);
        $this->assertDatabaseHas('delivery_attempts', [
            'delivery_id' => $delivery->id,
            'attempt_number' => 1,
            'status' => 'failed',
        ]);

        $deliveryService->recordFailedAttempt(
            $delivery,
            'Customer unavailable again',
            'customer',
            $actor
        );

        $delivery->refresh();

        $this->assertSame('returning_to_shop', $delivery->status);

        $deliveryService->confirmReturnedToShop(
            $delivery,
            $actor
        );

        $delivery->refresh();

        $this->assertSame('returned_to_shop', $delivery->status);

        $return = $data['order']->returns()
            ->where('reason', 'delivery_failed')
            ->first();

        $this->assertNotNull($return);
        $this->assertSame('collected', $return->status);

        $returnItem = $return->items()->first();

        $this->assertNotNull($returnItem);
        $this->assertSame(2, (int) $returnItem->approved_quantity);

        // The COD amount was never collected, so inspection must not
        // create a customer refund for these undelivered quantities.
        app(OrderReturnService::class)->inspect(
            $return,
            [
                [
                    'return_item_id' => $returnItem->id,
                    'received_quantity' => 2,
                    'condition' => 'resalable',
                ],
            ],
            $actor
        );

        $this->assertSame(0, PaymentRefund::count());

        $data['order']->refresh();

        $this->assertSame('cancelled', $data['order']->status);
        $this->assertSame('unpaid', $data['order']->payment_status);
    }

    public function test_online_order_supports_multiple_partial_returns_without_duplicate_adjustments(): void
    {
        $data = $this->orderFixture('online', 2, 100);
        $actor = $data['fixture']['admin'];

        $this->createSuccessfulOnlinePayment($data);

        $data['order']->update([
            'status' => 'delivered',
            'fulfillment_status' => 'delivered',
            'delivered_at' => now(),
            'customer_received_at' => now(),
            'is_credited' => true,
        ]);

        $data['item']->update([
            'delivered_quantity' => 2,
        ]);

        // Use forceFill because financial fields may not be mass assignable.
        $data['fixture']['shop']->forceFill([
            'balance' => 200,
            'total_earnings' => 200,
        ])->save();

        $service = app(OrderReturnService::class);

        // First partial return.
        $first = $service->request(
            $data['order'],
            $data['user']->id,
            'damaged',
            'First item damaged',
            [
                [
                    'order_item_id' => $data['item']->id,
                    'quantity' => 1,
                ],
            ]
        );

        $service->shopRespond($first, 'accept', 'Accepted by shop');

        $firstItem = $first->items()->first();

        $first = $service->platformDecide(
            $first->fresh(),
            true,
            $actor,
            'Approved',
            'shop',
            [
                [
                    'return_item_id' => $firstItem->id,
                    'approved_quantity' => 1,
                ],
            ]
        );

        $service->markCollected($first);

        $service->inspect(
            $first->fresh(),
            [
                [
                    'return_item_id' => $firstItem->id,
                    'received_quantity' => 1,
                    'condition' => 'resalable',
                ],
            ],
            $actor
        );

        // The first completed return must leave one delivered unit
        // available for another return request.
        $data['item']->refresh();

        $this->assertSame(1, (int) $data['item']->returned_quantity);

        $this->assertDatabaseHas('payment_refunds', [
            'order_id' => $data['order']->id,
            'amount' => 100,
            'destination' => 'esewa',
            'status' => 'pending',
        ]);

        // Second partial return for the remaining delivered unit.
        $second = $service->request(
            $data['order']->fresh(),
            $data['user']->id,
            'defective',
            'Second item defective',
            [
                [
                    'order_item_id' => $data['item']->id,
                    'quantity' => 1,
                ],
            ]
        );

        $service->shopRespond($second, 'accept', 'Accepted by shop');

        $secondItem = $second->items()->first();

        $second = $service->platformDecide(
            $second->fresh(),
            true,
            $actor,
            'Approved',
            'shop',
            [
                [
                    'return_item_id' => $secondItem->id,
                    'approved_quantity' => 1,
                ],
            ]
        );

        $service->markCollected($second);

        $service->inspect(
            $second->fresh(),
            [
                [
                    'return_item_id' => $secondItem->id,
                    'received_quantity' => 1,
                    'condition' => 'resalable',
                ],
            ],
            $actor
        );

        $data['item']->refresh();
        $data['fixture']['shop']->refresh();
        $data['order']->refresh();

        $this->assertSame(2, (int) $data['item']->returned_quantity);

        $this->assertSame(
            2,
            PaymentRefund::where('order_id', $data['order']->id)->count()
        );

        $this->assertDatabaseCount('order_financial_adjustments', 2);
        $this->assertDatabaseCount('stock_adjustments', 2);

        // Two separate partial returns reverse the two units of vendor
        // earnings, without applying either adjustment twice.
        $this->assertEquals(0, (float) $data['fixture']['shop']->balance);
        $this->assertEquals(0, (float) $data['order']->vendor_earning);
    }
}
