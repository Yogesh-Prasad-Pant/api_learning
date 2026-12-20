<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('reviews', function (Blueprint $table) {
            $table->id();

            $table->foreignId('user_id')
                ->constrained()
                ->cascadeOnDelete();

            $table->foreignId('shop_id')
                ->nullable()
                ->constrained()
                ->cascadeOnDelete();

            $table->foreignId('product_id')
                ->nullable()
                ->constrained()
                ->cascadeOnDelete();

            $table->foreignId('order_id')
                ->constrained()
                ->cascadeOnDelete();

            $table->foreignId('order_item_id')
                ->nullable()
                ->constrained()
                ->cascadeOnDelete();

            $table->unsignedTinyInteger('rating');
            $table->string('title')->nullable();
            $table->text('body')->nullable();

            $table->string('status')->default('pending')->index();

            $table->foreignId('moderated_by')
                ->nullable()
                ->constrained('admins')
                ->nullOnDelete();

            $table->text('moderation_note')->nullable();
            $table->timestamp('moderated_at')->nullable();

            $table->timestamps();

            // One shop review per customer per shop order.
            $table->unique(
                ['user_id', 'order_id', 'shop_id'],
                'reviews_customer_order_shop_unique'
            );

            // One product review per customer per purchased order item.
            $table->unique(
                ['user_id', 'order_item_id'],
                'reviews_customer_order_item_unique'
            );

            $table->index(['shop_id', 'status']);
            $table->index(['product_id', 'status']);
            $table->index(['order_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reviews');
    }
};
