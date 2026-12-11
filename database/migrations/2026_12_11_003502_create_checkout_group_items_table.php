<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('checkout_group_items', function (Blueprint $table) {
            $table->id();

            $table->foreignId('checkout_group_id')
                ->constrained()
                ->cascadeOnDelete();

            // Original cart item reference, retained as a snapshot.
            // No foreign key because the cart item will eventually be deleted.
            $table->unsignedBigInteger('cart_item_id')->nullable();

            $table->foreignId('shop_product_id')
                ->constrained('shop_products')
                ->restrictOnDelete();

            $table->unsignedInteger('quantity');

            $table->decimal('unit_price', 12, 2);
            $table->decimal('line_total', 12, 2);

            // Preserve product variations and selected attributes.
            $table->json('attributes')->nullable();

            $table->timestamps();

            $table->index('cart_item_id');
            $table->index('shop_product_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('checkout_group_items');
    }
};
