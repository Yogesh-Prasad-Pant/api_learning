<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('order_items', function (Blueprint $table) {
            $table->string('customer_decision')->default('not_required');
            $table->timestamp('customer_approval_expires_at')->nullable();
            $table->timestamp('customer_decided_at')->nullable();
            $table->timestamp('customer_approval_reminded_at')->nullable();

            $table->string('fulfillment_status')->default('pending');
            $table->unsignedInteger('delivered_quantity')->default(0);
            $table->unsignedInteger('returned_quantity')->default(0);

            $table->unsignedInteger('shop_cancellation_quantity')->default(0);
            $table->text('shop_cancellation_reason')->nullable();
            $table->string('shop_cancellation_status')->default('none');
            $table->timestamp('shop_cancellation_requested_at')->nullable();
            $table->timestamp('shop_cancellation_reviewed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('order_items', function (Blueprint $table) {
            $table->dropColumn([
                'customer_decision',
                'customer_approval_expires_at',
                'customer_decided_at',
                'customer_approval_reminded_at',
                'fulfillment_status',
                'delivered_quantity',
                'returned_quantity',
                'shop_cancellation_quantity',
                'shop_cancellation_reason',
                'shop_cancellation_status',
                'shop_cancellation_requested_at',
                'shop_cancellation_reviewed_at',
            ]);
        });
    }
};