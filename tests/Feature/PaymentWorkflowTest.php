<?php

namespace Tests\Feature;

use App\Http\Controllers\Payment\EsewaPaymentController;
use App\Http\Controllers\Payment\KhaltiPaymentController;
use App\Models\Admin;
use App\Models\Checkout;
use App\Models\CheckoutGroup;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\Product;
use App\Models\Shop;
use App\Models\ShopProduct;
use App\Models\StockReservation;
use App\Models\User;
use App\Services\CheckoutGroupPaymentService;
use App\Services\EsewaService;
use App\Services\KhaltiService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class PaymentWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private function customer(): User
    {
        return User::create([
            'name' => 'Payment Customer',
            'email' => Str::uuid() . '@example.com',
            'password' => 'password',
            'status' => 'active',
        ]);
    }

    private function shopProduct(
        array $paymentMethods = ['esewa'],
        int $stock = 10,
        bool $canAcceptOrders = true
    ): array {
        $suffix = Str::uuid();

        $admin = Admin::forceCreate([
            'name' => 'Payment Shop Owner',
            'email' => $suffix . '@owner.test',
            'password' => 'password',
            'role' => 'admin',
            'status' => $canAcceptOrders ? 'active' : 'suspended',
            'kyc_status' => $canAcceptOrders ? 'verified' : 'pending',
            'is_verified' => $canAcceptOrders,
        ]);

        $shop = Shop::forceCreate([
            'admin_id' => $admin->id,
            'shop_name' => 'Payment Shop ' . $suffix,
            'slug' => 'payment-shop-' . $suffix,
            'status' => $canAcceptOrders ? 'active' : 'inactive',
            'accepted_payment_methods' => $paymentMethods,
        ]);

        $product = Product::create([
            'name' => 'Payment Product ' . $suffix,
            'slug' => 'payment-product-' . $suffix,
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

    private function checkoutGroup(
        User $user,
        string $paymentMethod = 'online',
        string $status = 'pending_payment',
        $expiresAt = null
    ): array {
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
            'status' => $status,
            'subtotal' => 0,
            'shipping_cost' => 0,
            'discount_amount' => 0,
            'total_amount' => 0,
            'expires_at' => $expiresAt ?? now()->addMinutes(10),
        ]);

        return compact('checkout', 'group');
    }

    private function addOrder(
        User $user,
        CheckoutGroup $group,
        array $fixture,
        int $quantity = 1,
        float $unitPrice = 100,
        ?int $reservedQuantity = null
    ): Order {
        $total = $quantity * $unitPrice;

        $address = [
            'address_line_1' => 'Test Street',
            'city' => 'Kathmandu',
            'country' => 'Nepal',
        ];

        $order = Order::create([
            'checkout_group_id' => $group->id,
            'shop_id' => $fixture['shop']->id,
            'user_id' => $user->id,
            'subtotal' => $total,
            'delivery_charge' => 0,
            'discount_amount' => 0,
            'total_price' => $total,
            'commission_rate' => 0,
            'commission_amount' => 0,
            'vendor_earning' => $total,
            'status' => 'pending',
            'payment_status' => 'unpaid',
            'payment_method' => $group->payment_method,
            'customer_name' => $user->name,
            'customer_phone' => '9800000000',
            'shipping_address' => $address,
            'billing_address' => $address,
        ]);

        $order->orderItems()->create([
            'product_id' => $fixture['product']->id,
            'shop_product_id' => $fixture['shopProduct']->id,
            'product_name' => $fixture['product']->name,
            'quantity' => $quantity,
            'unit_price' => $unitPrice,
            'total_item_price' => $total,
        ]);

        $reservedQuantity ??= $quantity;

        if ($reservedQuantity > 0) {
            StockReservation::create([
                'checkout_group_id' => $group->id,
                'shop_product_id' => $fixture['shopProduct']->id,
                'quantity' => $reservedQuantity,
                'status' => 'active',
                'expires_at' => now()->addMinutes(10),
            ]);
        }

        $group->update([
            'subtotal' => (float) $group->subtotal + $total,
            'total_amount' => (float) $group->total_amount + $total,
        ]);

        return $order;
    }

    private function makePayment(
        CheckoutGroup $group,
        string $method = 'esewa',
        float $amount = 100,
        string $status = 'pending',
        ?string $gatewayReference = null
    ): Payment {
        return Payment::create([
            'checkout_group_id' => $group->id,
            'payment_method' => $method,
            'transaction_code' => strtoupper($method) . '-' . Str::uuid(),
            'gateway_reference' => $gatewayReference,
            'amount' => $amount,
            'status' => $status,
        ]);
    }

    private function esewaSignature(array $data): string
    {
        $parts = [];

        foreach (explode(',', $data['signed_field_names']) as $field) {
            $parts[] = $field . '=' . $data[$field];
        }

        return base64_encode(hash_hmac(
            'sha256',
            implode(',', $parts),
            config('services.esewa.secret_key'),
            true
        ));
    }

    public function test_esewa_can_be_selected_for_a_group_with_different_shop_gateway_preferences(): void
    {
        $user = $this->customer();
        $group = $this->checkoutGroup($user)['group'];

        $esewaShop = $this->shopProduct(['esewa']);
        $khaltiShop = $this->shopProduct(['khalti']);

        $this->addOrder($user, $group, $esewaShop, 2);
        $this->addOrder($user, $group, $khaltiShop, 1);

        $payment = app(CheckoutGroupPaymentService::class)
            ->createPayment($user, $group->id, 'esewa');

        $this->assertSame('esewa', $payment->payment_method);
        $this->assertEquals(300, (float) $payment->amount);
        $this->assertSame('pending', $payment->status);
    }

    public function test_khalti_can_be_selected_for_a_group_with_different_shop_gateway_preferences(): void
    {
        $user = $this->customer();
        $group = $this->checkoutGroup($user)['group'];

        $esewaShop = $this->shopProduct(['esewa']);
        $khaltiShop = $this->shopProduct(['khalti']);

        $this->addOrder($user, $group, $esewaShop, 1);
        $this->addOrder($user, $group, $khaltiShop, 2);

        $payment = app(CheckoutGroupPaymentService::class)
            ->createPayment($user, $group->id, 'khalti');

        $this->assertSame('khalti', $payment->payment_method);
        $this->assertEquals(300, (float) $payment->amount);
    }

    public function test_online_payment_cannot_be_created_for_cod_group(): void
    {
        $user = $this->customer();
        $group = $this->checkoutGroup($user, 'cod')['group'];

        $this->expectException(ValidationException::class);

        app(CheckoutGroupPaymentService::class)
            ->createPayment($user, $group->id, 'esewa');
    }

    public function test_unsupported_gateway_is_rejected(): void
    {
        $user = $this->customer();
        $group = $this->checkoutGroup($user)['group'];

        $this->expectException(ValidationException::class);

        app(CheckoutGroupPaymentService::class)
            ->createPayment($user, $group->id, 'cod');
    }

    public function test_expired_checkout_group_cannot_start_payment(): void
    {
        $user = $this->customer();

        $group = $this->checkoutGroup(
            $user,
            'online',
            'pending_payment',
            now()->subMinute()
        )['group'];

        $this->expectException(ValidationException::class);

        app(CheckoutGroupPaymentService::class)
            ->createPayment($user, $group->id, 'esewa');
    }

    public function test_customer_cannot_start_payment_for_another_customers_group(): void
    {
        $owner = $this->customer();
        $otherCustomer = $this->customer();

        $group = $this->checkoutGroup($owner)['group'];

        $this->expectException(ModelNotFoundException::class);

        app(CheckoutGroupPaymentService::class)
            ->createPayment($otherCustomer, $group->id, 'esewa');
    }

    public function test_same_pending_provider_attempt_is_reused_and_provider_switch_is_blocked(): void
    {
        $user = $this->customer();
        $group = $this->checkoutGroup($user)['group'];
        $fixture = $this->shopProduct();

        $this->addOrder($user, $group, $fixture);

        $service = app(CheckoutGroupPaymentService::class);

        $first = $service->createPayment($user, $group->id, 'esewa');
        $same = $service->createPayment($user, $group->id, 'esewa');

        $this->assertSame($first->id, $same->id);
        $this->assertDatabaseCount('payments', 1);

        try {
            $service->createPayment($user, $group->id, 'khalti');
            $this->fail('A different provider should not start while the first attempt is pending.');
        } catch (ValidationException $exception) {
            $this->assertNotEmpty($exception->errors());
        }

        $this->assertDatabaseCount('payments', 1);
    }

    public function test_failed_attempt_allows_retry_but_reconciliation_required_blocks_it(): void
    {
        $user = $this->customer();
        $group = $this->checkoutGroup($user)['group'];
        $fixture = $this->shopProduct();

        $this->addOrder($user, $group, $fixture);

        $service = app(CheckoutGroupPaymentService::class);

        $first = $service->createPayment($user, $group->id, 'esewa');

        $service->markAttemptTerminal(
            $first->id,
            'failed',
            ['status' => 'failed']
        );

        $second = $service->createPayment($user, $group->id, 'khalti');

        $this->assertNotSame($first->id, $second->id);
        $this->assertSame('pending', $second->status);

        $second->update([
            'status' => 'reconciliation_required',
        ]);

        try {
            $service->createPayment($user, $group->id, 'esewa');
            $this->fail('Reconciliation-required attempts must block a new attempt.');
        } catch (ValidationException $exception) {
            $this->assertNotEmpty($exception->errors());
        }

        $this->assertDatabaseCount('payments', 2);
    }

    public function test_khalti_initiation_state_transitions_are_safe_and_idempotent(): void
    {
        $user = $this->customer();
        $group = $this->checkoutGroup($user)['group'];
        $payment = $this->makePayment($group, 'khalti');

        $service = app(CheckoutGroupPaymentService::class);

        $first = $service->prepareKhaltiInitiation($payment->id);

        $this->assertSame('initiate', $first['state']);

        $payment->refresh();
        $this->assertSame('initiating', $payment->status);

        $second = $service->prepareKhaltiInitiation($payment->id);

        $this->assertSame('in_progress', $second['state']);

        $service->storeKhaltiInitiation($payment->id, [
            'pidx' => 'KHALTI-PIDX-001',
            'payment_url' => 'https://example.test/pay/001',
        ]);

        $payment->refresh();

        $this->assertSame('pending', $payment->status);
        $this->assertSame('KHALTI-PIDX-001', $payment->gateway_reference);

        $ready = $service->prepareKhaltiInitiation($payment->id);

        $this->assertSame('ready', $ready['state']);
        $this->assertSame('KHALTI-PIDX-001', $ready['pidx']);

        $uncertain = $this->makePayment(
            $group,
            'khalti',
            100,
            'initiating'
        );

        $service->markKhaltiInitiationUncertain(
            $uncertain->id,
            'Gateway connection timed out.'
        );

        $uncertain->refresh();

        $this->assertSame('reconciliation_required', $uncertain->status);
        $this->assertSame(
            'Gateway connection timed out.',
            $uncertain->raw_response['initiation_error']
        );
    }

    public function test_esewa_signature_and_amount_validation_work(): void
    {
        config([
            'services.esewa.secret_key' => 'test-esewa-secret',
            'services.esewa.merchant_code' => 'EPAYTEST',
        ]);

        $data = [
            'total_amount' => '100.00',
            'transaction_uuid' => 'ESEWA-TEST-001',
            'product_code' => 'EPAYTEST',
            'signed_field_names' => 'total_amount,transaction_uuid,product_code',
        ];

        $data['signature'] = $this->esewaSignature($data);

        $service = app(EsewaService::class);

        $this->assertTrue($service->verifyResponseSignature($data));
        $this->assertTrue($service->amountMatches('100.00', 100));
        $this->assertTrue($service->amountMatches('1,000.00', 1000));
        $this->assertFalse($service->amountMatches('101.00', 100));
        $this->assertFalse($service->amountMatches('invalid', 100));

        $data['total_amount'] = '900.00';

        $this->assertFalse($service->verifyResponseSignature($data));
    }

    public function test_esewa_callback_requires_gateway_verification_before_completing_payment(): void
    {
        Notification::fake();

        config([
            'services.esewa.secret_key' => 'test-esewa-secret',
            'services.esewa.merchant_code' => 'EPAYTEST',
        ]);

        $user = $this->customer();
        $group = $this->checkoutGroup($user)['group'];
        $fixture = $this->shopProduct();

        $this->addOrder($user, $group, $fixture);

        $payment = $this->makePayment($group, 'esewa');

        $callback = [
            'status' => 'COMPLETE',
            'total_amount' => '100.00',
            'transaction_uuid' => $payment->transaction_code,
            'product_code' => 'EPAYTEST',
            'signed_field_names' => 'total_amount,transaction_uuid,product_code',
        ];

        $callback['signature'] = $this->esewaSignature($callback);

        Http::fake([
            '*' => Http::response([
                'status' => 'COMPLETE',
                'total_amount' => '100.00',
                'transaction_uuid' => $payment->transaction_code,
                'product_code' => 'EPAYTEST',
                'ref_id' => 'ESEWA-REF-001',
            ], 200),
        ]);

        $encoded = base64_encode(json_encode($callback));

        $request = Request::create(
            '/payment/esewa/success?data=' . urlencode($encoded),
            'GET'
        );

        $response = app(EsewaPaymentController::class)->success(
            $request,
            app(EsewaService::class),
            app(CheckoutGroupPaymentService::class)
        );

        $this->assertSame(200, $response->getStatusCode());

        $payment->refresh();

        $this->assertSame('successful', $payment->status);
        $this->assertSame('ESEWA-REF-001', $payment->gateway_reference);

        Http::assertSent(function ($request) {
            $url = $request->url();
            return str_starts_with(
                $url,
                config('services.esewa.status_url')
            )
            && str_contains($url, 'product_code=')
            && str_contains($url, 'transaction_uuid=');
        });
    }

    public function test_esewa_invalid_signature_is_rejected_without_gateway_lookup(): void
    {
        config([
            'services.esewa.secret_key' => 'test-esewa-secret',
            'services.esewa.merchant_code' => 'EPAYTEST',
        ]);

        $user = $this->customer();
        $group = $this->checkoutGroup($user)['group'];
        $payment = $this->makePayment($group, 'esewa');

        $callback = [
            'status' => 'COMPLETE',
            'total_amount' => '100.00',
            'transaction_uuid' => $payment->transaction_code,
            'product_code' => 'EPAYTEST',
            'signed_field_names' => 'total_amount,transaction_uuid,product_code',
            'signature' => 'invalid-signature',
        ];

        Http::fake();

        $encoded = base64_encode(json_encode($callback));

        $request = Request::create(
            '/payment/esewa/success?data=' . urlencode($encoded),
            'GET'
        );

        $response = app(EsewaPaymentController::class)->success(
            $request,
            app(EsewaService::class),
            app(CheckoutGroupPaymentService::class)
        );

        $this->assertSame(422, $response->getStatusCode());

        $payment->refresh();

        $this->assertSame('pending', $payment->status);

        Http::assertNothingSent();
    }

    public function test_khalti_callback_uses_gateway_lookup_before_completing_payment(): void
    {
        Notification::fake();

        config([
            'services.khalti.secret_key' => 'test-khalti-secret',
        ]);

        $user = $this->customer();
        $group = $this->checkoutGroup($user)['group'];
        $fixture = $this->shopProduct();

        $this->addOrder($user, $group, $fixture);

        $payment = $this->makePayment(
            $group,
            'khalti',
            100,
            'pending',
            'KHALTI-PIDX-001'
        );

        Http::fake([
            '*' => Http::response([
                'pidx' => 'KHALTI-PIDX-001',
                'status' => 'Completed',
                'total_amount' => 10000,
            ], 200),
        ]);

        $request = Request::create(
            '/payment/khalti/return?pidx=KHALTI-PIDX-001',
            'GET'
        );

        $response = app(KhaltiPaymentController::class)->callback(
            $request,
            app(KhaltiService::class),
            app(CheckoutGroupPaymentService::class)
        );

        $this->assertSame(200, $response->getStatusCode());

        $payment->refresh();

        $this->assertSame('successful', $payment->status);

        Http::assertSent(fn ($request) =>
            str_contains($request->url(), '/epayment/lookup/')
            && $request['pidx'] === 'KHALTI-PIDX-001'
        );
    }

    public function test_successful_multi_shop_payment_deducts_stock_once_and_creates_allocations(): void
    {
        Notification::fake();

        $user = $this->customer();
        $group = $this->checkoutGroup($user)['group'];

        $firstShop = $this->shopProduct(['esewa'], 10);
        $secondShop = $this->shopProduct(['khalti'], 10);

        $firstOrder = $this->addOrder($user, $group, $firstShop, 2);
        $secondOrder = $this->addOrder($user, $group, $secondShop, 1);

        $payment = $this->makePayment($group, 'esewa', 300);

        $service = app(CheckoutGroupPaymentService::class);

        $completed = $service->completePayment(
            $payment->id,
            'GROUP-GATEWAY-REF-001',
            ['status' => 'COMPLETE']
        );

        $this->assertTrue($completed);

        $payment->refresh();
        $group->refresh();
        $firstOrder->refresh();
        $secondOrder->refresh();

        $this->assertSame('successful', $payment->status);
        $this->assertSame('GROUP-GATEWAY-REF-001', $payment->gateway_reference);

        $this->assertSame('completed', $group->status);

        $this->assertSame('paid', $firstOrder->payment_status);
        $this->assertSame('paid', $secondOrder->payment_status);

        // The shared gateway reference belongs to Payment, not each Order.
        $this->assertNull($firstOrder->transaction_id);
        $this->assertNull($secondOrder->transaction_id);

        $this->assertSame(8, (int) $firstShop['shopProduct']->fresh()->stock);
        $this->assertSame(9, (int) $secondShop['shopProduct']->fresh()->stock);

        $this->assertDatabaseCount('payment_allocations', 2);

        $this->assertDatabaseHas('payment_allocations', [
            'payment_id' => $payment->id,
            'order_id' => $firstOrder->id,
            'amount' => 200,
        ]);

        $this->assertDatabaseHas('payment_allocations', [
            'payment_id' => $payment->id,
            'order_id' => $secondOrder->id,
            'amount' => 100,
        ]);

        $this->assertDatabaseHas('stock_reservations', [
            'checkout_group_id' => $group->id,
            'shop_product_id' => $firstShop['shopProduct']->id,
            'status' => 'converted',
        ]);

        // A repeated gateway callback must not deduct stock a second time.
        $this->assertTrue($service->completePayment(
            $payment->id,
            'GROUP-GATEWAY-REF-001',
            ['status' => 'COMPLETE']
        ));

        $this->assertSame(8, (int) $firstShop['shopProduct']->fresh()->stock);
        $this->assertSame(9, (int) $secondShop['shopProduct']->fresh()->stock);
        $this->assertDatabaseCount('payment_allocations', 2);
    }

    public function test_payment_amount_mismatch_requires_reconciliation_without_deducting_stock(): void
    {
        $user = $this->customer();
        $group = $this->checkoutGroup($user)['group'];
        $fixture = $this->shopProduct(stock: 10);

        $this->addOrder($user, $group, $fixture, 2);

        $payment = $this->makePayment($group, 'esewa', 199);

        $completed = app(CheckoutGroupPaymentService::class)
            ->completePayment(
                $payment->id,
                'GATEWAY-REF-MISMATCH',
                ['status' => 'COMPLETE']
            );

        $this->assertFalse($completed);

        $payment->refresh();

        $this->assertSame('reconciliation_required', $payment->status);
        $this->assertSame(10, (int) $fixture['shopProduct']->fresh()->stock);

        $this->assertDatabaseHas('stock_reservations', [
            'checkout_group_id' => $group->id,
            'status' => 'active',
        ]);

        $this->assertDatabaseCount('payment_allocations', 0);
    }

    public function test_reservation_quantity_mismatch_requires_reconciliation_without_deducting_stock(): void
    {
        $user = $this->customer();
        $group = $this->checkoutGroup($user)['group'];
        $fixture = $this->shopProduct(stock: 10);

        // The order requires two units, but only one unit was reserved.
        $this->addOrder(
            $user,
            $group,
            $fixture,
            2,
            100,
            1
        );

        $payment = $this->makePayment($group, 'esewa', 200);

        $completed = app(CheckoutGroupPaymentService::class)
            ->completePayment(
                $payment->id,
                'GATEWAY-REF-RESERVATION-MISMATCH',
                ['status' => 'COMPLETE']
            );

        $this->assertFalse($completed);

        $payment->refresh();

        $this->assertSame('reconciliation_required', $payment->status);
        $this->assertSame(10, (int) $fixture['shopProduct']->fresh()->stock);
        $this->assertDatabaseCount('payment_allocations', 0);
    }
}
