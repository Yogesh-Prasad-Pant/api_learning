<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cart_items', function (Blueprint $table) {
            $table->index(
                ['cart_id', 'shop_product_id'],
                'cart_items_cart_product_index'
            );
        });

        Schema::table('checkout_group_items', function (Blueprint $table) {
            $table->index(
                ['checkout_group_id', 'shop_product_id'],
                'checkout_group_items_group_product_index'
            );
        });

        Schema::table('stock_reservations', function (Blueprint $table) {
            $table->index(
                ['shop_product_id', 'status', 'expires_at'],
                'stock_reservations_product_status_expiry_index'
            );
        });

        Schema::table('checkout_groups', function (Blueprint $table) {
            $table->index(
                ['status', 'expires_at'],
                'checkout_groups_status_expiry_index'
            );
        });
    }

    public function down(): void
    {
        Schema::table('cart_items', function (Blueprint $table) {
            $table->dropIndex('cart_items_cart_product_index');
        });

        Schema::table('checkout_group_items', function (Blueprint $table) {
            $table->dropIndex('checkout_group_items_group_product_index');
        });

        Schema::table('stock_reservations', function (Blueprint $table) {
            $table->dropIndex('stock_reservations_product_status_expiry_index');
        });

        Schema::table('checkout_groups', function (Blueprint $table) {
            $table->dropIndex('checkout_groups_status_expiry_index');
        });
    }
};
