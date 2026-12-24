<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shop_products', function (Blueprint $table) {
            $table->index(
                ['shop_id', 'is_available', 'deleted_at', 'id'],
                'shop_products_storefront_lookup_index'
            );
        });

        Schema::table('product_images', function (Blueprint $table) {
            $table->index(
                ['product_id', 'sort_order'],
                'product_images_product_sort_index'
            );
        });
    }

    public function down(): void
    {
        Schema::table('shop_products', function (Blueprint $table) {
            $table->dropIndex('shop_products_storefront_lookup_index');
        });

        Schema::table('product_images', function (Blueprint $table) {
            $table->dropIndex('product_images_product_sort_index');
        });
    }
};