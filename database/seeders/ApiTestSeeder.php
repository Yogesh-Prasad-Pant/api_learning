<?php

namespace Database\Seeders;

use App\Models\{Admin, CategoryRequest, Checkout, Delivery, Order, OrderReturn, Payment, PaymentAllocation,
    PaymentRefund, PayoutRequest, Review, ReviewReport, Shop, ShopProduct, User};
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\{DB, Hash, Storage};
use Illuminate\Support\Str;

/**
 * Records in every state the API tests need. TEST DATABASES ONLY.
 * php artisan db:seed --class=ApiTestSeeder   (run after DatabaseSeeder)
 */
class ApiTestSeeder extends Seeder
{
    private User $user;
    private Shop $shop;
    private ShopProduct $stock;
    private array $ids = [];

    public function run(): void
    {
        if (app()->isProduction()) {
            throw new \RuntimeException('ApiTestSeeder must not run in production.');
        }

        $this->user = User::where('email', 'customer@example.com')->firstOrFail();
        $other = User::where('email', '!=', $this->user->email)->firstOrFail();
        $vendor = Admin::where('email', 'vendor1@shop.com')->firstOrFail();
        $super = Admin::where('role', 'super_admin')->firstOrFail();
        $this->shop = Shop::where('slug', 'johns-tech-world')->firstOrFail();
        $this->stock = ShopProduct::with('product')->where('shop_id', $this->shop->id)
            ->where('is_available', true)->where('stock', '>', 0)->firstOrFail();
        $this->stock->forceFill(['stock' => 500, 'max_order' => 50])->save();
        Shop::query()->update(['accepted_payment_methods' => json_encode(['cod', 'esewa', 'khalti'])]);
        $this->shop->forceFill(['balance' => 100000, 'total_earnings' => 100000])->save();

        // Orders
        [$order, $item] = $this->order('delivered');
        $this->put(['delivered_order_id' => $order->id, 'delivered_item_id' => $item->id, 'delivered_order_number' => $order->order_number]);

        [$order, $item] = $this->order('pending');
        $this->put(['pending_order_id' => $order->id, 'pending_item_id' => $item->id]);

        [$order, $item] = $this->order('awaiting_customer_approval');
        $item->forceFill(['status' => 'partially_accepted', 'accepted_quantity' => 1, 'rejected_quantity' => 1,
            'customer_decision' => 'pending', 'customer_approval_expires_at' => now()->addDay()])->save();
        $this->put(['awaiting_order_id' => $order->id, 'awaiting_item_id' => $item->id]);

        [$order] = $this->order('accepted');
        $this->put(['stage_order_id' => $order->id]);

        [$order, $item] = $this->order('accepted');
        $this->put(['cancel_order_id' => $order->id, 'cancel_item_id' => $item->id]);

        [$order, $item] = $this->order('accepted');
        $item->forceFill(['shop_cancellation_status' => 'pending', 'shop_cancellation_quantity' => 1,
            'shop_cancellation_reason' => 'Damaged stock', 'shop_cancellation_requested_at' => now()])->save();
        $this->put(['decide_order_id' => $order->id, 'decide_item_id' => $item->id]);

        // Returns, one per stage
        foreach (['shop' => 'pending_shop_response', 'platform' => 'awaiting_platform_decision',
                  'collect' => 'collection_pending', 'inspect' => 'collected'] as $key => $status) {
            [$order, $item] = $this->order('delivered');
            $return = OrderReturn::forceCreate(['order_id' => $order->id, 'customer_id' => $this->user->id,
                'reason' => 'damaged', 'status' => $status]);
            $line = $return->items()->forceCreate(['order_return_id' => $return->id, 'order_item_id' => $item->id,
                'requested_quantity' => 1, 'approved_quantity' => in_array($status, ['collection_pending', 'collected']) ? 1 : 0]);
            $this->put(["{$key}_return_order_id" => $order->id, "{$key}_return_id" => $return->id, "{$key}_return_item_id" => $line->id]);
        }

        // Deliveries, one per action
        foreach (['new' => 'ready_for_pickup', 'regen' => 'out_for_delivery', 'otp' => 'out_for_delivery',
                  'failed' => 'out_for_delivery', 'returning' => 'returning_to_shop'] as $key => $status) {
            [$order, $item] = $this->order('accepted');
            $order->forceFill(['fulfillment_status' => $status === 'returning_to_shop' ? 'return_pending' : $status])->save();
            $delivery = Delivery::forceCreate(['order_id' => $order->id, 'delivery_number' => 'DLV-' . Str::upper(Str::random(10)),
                'status' => $status, 'otp_hash' => Hash::make('123456'), 'otp_expires_at' => now()->addDay()]);
            $this->put(["{$key}_delivery_id" => $delivery->id, "{$key}_delivery_item_id" => $item->id]);
        }
        $this->put(['delivery_otp' => '123456']);

        // Refund on a paid online order
        [$order, $item] = $this->order('delivered', 'online');
        $payment = Payment::create(['checkout_group_id' => $order->checkout_group_id, 'payment_method' => 'esewa',
            'transaction_code' => 'TEST-' . Str::uuid(), 'gateway_reference' => 'REF-' . Str::uuid(),
            'amount' => $order->total_price, 'status' => 'successful']);
        PaymentAllocation::create(['payment_id' => $payment->id, 'order_id' => $order->id, 'amount' => $order->total_price]);
        $refund = PaymentRefund::create(['payment_id' => $payment->id, 'order_id' => $order->id, 'order_item_id' => $item->id,
            'reference_key' => 'TEST-' . Str::uuid(), 'amount' => $item->unit_price, 'reason' => 'return',
            'recipient' => 'customer', 'destination' => 'esewa', 'status' => 'pending', 'requested_at' => now()]);
        $this->put(['seeded_refund_id' => $refund->id]);

        // Unpaid online order awaiting payment, for payment initiation
        [$order] = $this->order('pending', 'online');
        $order->forceFill(['payment_status' => 'unpaid'])->save();
        $order->checkoutGroup->forceFill(['status' => 'pending_payment', 'expires_at' => now()->addDay()])->save();
        $this->put(['online_group_id' => $order->checkout_group_id]);

        // Reviews written by another customer, plus a report
        foreach (['approved', 'pending'] as $status) {
            [$order] = $this->order('delivered', 'cod', $other);
            $review = Review::create(['user_id' => $other->id, 'shop_id' => $this->shop->id, 'order_id' => $order->id,
                'rating' => 5, 'title' => 'Good', 'body' => 'Seeded review', 'status' => $status]);
            $this->put(["{$status}_review_id" => $review->id]);
        }
        $report = ReviewReport::create(['review_id' => $this->ids['approved_review_id'], 'user_id' => $other->id,
            'reason' => 'spam', 'status' => 'pending']);
        $this->put(['seeded_report_id' => $report->id]);

        // Payout and category requests
        // On vendor1's other shop, so it does not block the vendor's own payout request
        $second = Shop::where('slug', 'johns-fresh-mart')->firstOrFail();
        $second->forceFill(['balance' => 100000])->save();
        $payout = PayoutRequest::create(['shop_id' => $second->id, 'amount' => 500, 'payment_method' => 'ESEWA',
            'payment_details' => ['account' => '9800000000'], 'status' => 'pending']);
        $this->put(['seeded_payout_id' => $payout->id]);
        foreach (['approve', 'reject'] as $key) {
            $request = CategoryRequest::forceCreate(['shop_id' => $this->shop->id, 'admin_id' => $vendor->id,
                'name' => "Seeded {$key} category", 'status' => 'pending']);
            $this->put(["{$key}_request_id" => $request->id]);
        }

        // A vendor waiting for KYC review
        Storage::disk('private')->put('kyc_documents/seeded.pdf', '%PDF-1.4 test');
        $applicant = Admin::forceCreate(['name' => 'KYC Applicant', 'email' => 'kyc.applicant@example.com',
            'password' => 'password123', 'role' => 'admin', 'status' => 'active', 'kyc_status' => 'pending',
            'id_proof_type' => 'citizenship', 'id_proof_path' => 'kyc_documents/seeded.pdf']);
        $this->put(['seeded_admin_id' => $applicant->id]);

        // Unread notifications
        foreach (['customer' => $this->user, 'vendor' => $vendor, 'superadmin' => $super] as $key => $who) {
            $id = (string) Str::uuid();
            DB::table('notifications')->insert(['id' => $id, 'type' => 'Tests\\Seeded', 'notifiable_type' => $who->getMorphClass(),
                'notifiable_id' => $who->id, 'data' => json_encode(['message' => 'Seeded']), 'created_at' => now(), 'updated_at' => now()]);
            $this->put(["{$key}_notification_id" => $id]);
        }

        file_put_contents(storage_path('app/api-test-ids.json'), json_encode($this->ids, JSON_PRETTY_PRINT));
    }

    private function put(array $values): void
    {
        $this->ids = array_merge($this->ids, $values);
    }

    private function address(): array
    {
        return ['full_name' => 'Test User', 'phone' => '9800000000', 'address_line_1' => 'Main Road',
            'city' => 'Dhangadhi', 'country' => 'Nepal'];
    }

    private function checkout(string $status, ?User $user = null): Checkout
    {
        $user ??= $this->user;

        return Checkout::create(['user_id' => $user->id, 'customer_name' => $user->name, 'customer_phone' => '9800000000',
            'shipping_address' => $this->address(), 'billing_address' => $this->address(), 'status' => $status]);
    }

    /** One order with a single item (quantity 2) in the given fulfilment state. */
    private function order(string $state, string $method = 'cod', ?User $user = null): array
    {
        $user ??= $this->user;
        $price = (float) $this->stock->price;
        $total = $price * 2;
        $delivered = $state === 'delivered';
        $pending = $state === 'pending';

        $group = $this->checkout('reserved', $user)->groups()->create([
            'payment_method' => $method, 'status' => 'completed', 'subtotal' => $total, 'shipping_cost' => 0,
            'discount_amount' => 0, 'total_amount' => $total, 'expires_at' => now()->addDay()]);

        $order = Order::create(['checkout_group_id' => $group->id, 'shop_id' => $this->shop->id, 'user_id' => $user->id,
            'subtotal' => $total, 'delivery_charge' => 0, 'discount_amount' => 0, 'total_price' => $total,
            'commission_rate' => 0, 'commission_amount' => 0, 'vendor_earning' => $total,
            'status' => $delivered ? 'delivered' : ($pending ? 'pending' : 'processing'),
            'payment_status' => ($delivered || $method === 'online') ? 'paid' : 'unpaid', 'payment_method' => $method,
            'customer_name' => $user->name, 'customer_phone' => '9800000000',
            'shipping_address' => $this->address(), 'billing_address' => $this->address()]);
        $order->forceFill(['fulfillment_status' => $state]
            + ($delivered ? ['delivered_at' => now(), 'customer_received_at' => now(), 'is_credited' => true] : []))->save();

        $item = $order->orderItems()->create(['product_id' => $this->stock->product_id, 'shop_product_id' => $this->stock->id,
            'product_name' => $this->stock->product->name, 'quantity' => 2, 'unit_price' => $price, 'total_item_price' => $total]);
        $item->forceFill(['status' => $pending ? 'pending' : 'accepted', 'accepted_quantity' => $pending ? 0 : 2,
            'rejected_quantity' => 0, 'delivered_quantity' => $delivered ? 2 : 0,
            'customer_decision' => 'not_required', 'fulfillment_status' => $pending ? 'pending' : ($delivered ? 'delivered' : 'accepted')])->save();

        return [$order, $item];
    }
}
