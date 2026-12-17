<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class DatabaseMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_all_critical_marketplace_tables_exist(): void
    {
        $tables = [
            'users',
            'admins',
            'shops',
            'products',
            'shop_products',
            'carts',
            'cart_items',
            'checkouts',
            'checkout_groups',
            'checkout_group_items',
            'stock_reservations',
            'orders',
            'order_items',
            'payments',
            'payment_allocations',
            'deliveries',
            'order_returns',
            'order_return_items',
            'payment_refunds',
            'order_financial_adjustments',
            'payout_requests',
            'stock_adjustments',
        ];

        foreach ($tables as $table) {
            $this->assertTrue(
                Schema::hasTable($table),
                "Missing database table: {$table}"
            );
        }
    }

    public function test_critical_order_columns_exist(): void
    {
        $columns = [
            'delivery_charge',
            'cod_collectible_amount',
            'fulfillment_status',
            'payment_status',
            'payment_method',
            'checkout_group_id',
        ];

        foreach ($columns as $column) {
            $this->assertTrue(
                Schema::hasColumn('orders', $column),
                "Missing orders column: {$column}"
            );
        }
    }

    public function test_critical_order_item_fulfillment_columns_exist(): void
    {
        $columns = [
            'accepted_quantity',
            'rejected_quantity',
            'customer_decision',
            'customer_approval_expires_at',
            'fulfillment_status',
            'delivered_quantity',
            'returned_quantity',
            'shop_cancellation_quantity',
            'shop_cancellation_status',
        ];

        foreach ($columns as $column) {
            $this->assertTrue(
                Schema::hasColumn('order_items', $column),
                "Missing order_items column: {$column}"
            );
        }
    }

    public function test_refund_review_columns_exist(): void
    {
        $this->assertTrue(
            Schema::hasColumn('payment_refunds', 'reviewed_by_admin_id')
        );

        $this->assertTrue(
            Schema::hasColumn('payment_refunds', 'admin_note')
        );
    }
}
