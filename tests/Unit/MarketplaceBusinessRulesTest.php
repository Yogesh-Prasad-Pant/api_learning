<?php

namespace Tests\Unit;

use App\Models\Admin;
use App\Models\Order;
use App\Models\Shop;
use Tests\TestCase;

class MarketplaceBusinessRulesTest extends TestCase
{
    public function test_admin_must_be_active_kyc_verified_and_authorized_to_manage_business(): void
    {
        $admin = new Admin();

        $admin->status = 'active';
        $admin->kyc_status = 'verified';
        $admin->is_verified = true;

        $this->assertTrue($admin->canManageBusiness());
        $this->assertTrue($admin->canOperate());
    }

    public function test_inactive_admin_cannot_manage_business(): void
    {
        $admin = new Admin();

        $admin->status = 'suspended';
        $admin->kyc_status = 'verified';
        $admin->is_verified = true;

        $this->assertFalse($admin->canManageBusiness());
    }

    public function test_admin_with_pending_kyc_cannot_manage_business(): void
    {
        $admin = new Admin();

        $admin->status = 'active';
        $admin->kyc_status = 'pending';
        $admin->is_verified = true;

        $this->assertFalse($admin->canManageBusiness());
    }

    public function test_admin_without_is_verified_flag_cannot_manage_business(): void
    {
        $admin = new Admin();

        $admin->status = 'active';
        $admin->kyc_status = 'verified';
        $admin->is_verified = false;

        $this->assertFalse($admin->canManageBusiness());
    }

    public function test_shop_payment_methods_are_grouped_as_online_and_cod(): void
    {
        $shop = new Shop([
            'accepted_payment_methods' => ['esewa', 'khalti', 'cod'],
        ]);

        $this->assertTrue($shop->supportsOnlineCheckout());
        $this->assertTrue($shop->supportsCodCheckout());
        $this->assertTrue($shop->supportsCheckoutGroup('online'));
        $this->assertTrue($shop->supportsCheckoutGroup('cod'));
    }

    public function test_shop_without_online_method_cannot_join_online_checkout(): void
    {
        $shop = new Shop([
            'accepted_payment_methods' => ['cod'],
        ]);

        $this->assertFalse($shop->supportsOnlineCheckout());
        $this->assertTrue($shop->supportsCodCheckout());
        $this->assertFalse($shop->supportsCheckoutGroup('online'));
    }

    public function test_shop_without_cod_method_cannot_join_cod_checkout(): void
    {
        $shop = new Shop([
            'accepted_payment_methods' => ['esewa', 'khalti'],
        ]);

        $this->assertTrue($shop->supportsOnlineCheckout());
        $this->assertFalse($shop->supportsCodCheckout());
    }

    public function test_online_order_funds_require_payment_and_customer_receipt(): void
    {
        $order = new Order([
            'payment_method' => 'esewa',
            'payment_status' => 'paid',
            'customer_received_at' => null,
        ]);

        $this->assertFalse($order->canReleaseVendorFunds());

        $order->customer_received_at = now();

        $this->assertTrue($order->canReleaseVendorFunds());
    }

    public function test_cod_order_funds_require_delivered_status(): void
    {
        $order = new Order([
            'payment_method' => 'cod',
            'status' => 'processing',
        ]);

        $this->assertFalse($order->canReleaseVendorFunds());

        $order->status = 'delivered';

        $this->assertTrue($order->canReleaseVendorFunds());
    }

    public function test_order_can_be_returned_only_when_delivered_and_not_already_returned(): void
    {
        $order = new Order([
            'status' => 'processing',
            'return_status' => 'none',
        ]);

        $this->assertFalse($order->canBeReturned());

        $order->status = 'delivered';

        $this->assertTrue($order->canBeReturned());

        $order->return_status = 'requested';

        $this->assertFalse($order->canBeReturned());
    }
}
