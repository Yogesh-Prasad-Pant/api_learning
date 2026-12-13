<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('checkout_groups', function (Blueprint $table) {
            $table->id();

            $table->foreignId('checkout_id')
                ->constrained()
                ->cascadeOnDelete();

            // Allowed checkout categories: online, cod.
            $table->string('payment_method');

            // Group lifecycle.
            $table->string('status')->default('pending')->index();

            // Financial snapshot for this payment group.
            $table->decimal('subtotal', 15, 2)->default(0);
            $table->decimal('shipping_cost', 15, 2)->default(0);
            $table->decimal('discount_amount', 15, 2)->default(0);
            $table->decimal('total_amount', 15, 2)->default(0);

            // Used later by the reservation/expiry workflow.
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();

            $table->timestamps();

            // One group per payment method within a checkout.
            $table->unique(
                ['checkout_id', 'payment_method'],
                'checkout_payment_method_unique'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('checkout_groups');
    }
};