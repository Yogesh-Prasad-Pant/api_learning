<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('order_returns', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained()->restrictOnDelete();
            $table->foreignId('customer_id')->constrained('users')->restrictOnDelete();

            $table->string('reason');
            $table->text('customer_note')->nullable();
            $table->string('status')->default('pending_shop_response')->index();

            $table->text('shop_response')->nullable();
            $table->timestamp('shop_responded_at')->nullable();

            $table->string('platform_decision')->nullable();
            $table->text('platform_note')->nullable();
            $table->foreignId('decided_by_admin_id')->nullable()->constrained('admins')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();

            $table->timestamp('collected_at')->nullable();
            $table->timestamp('inspected_at')->nullable();
            $table->string('inspection_condition')->nullable();

            $table->decimal('refund_amount', 15, 2)->default(0);
            $table->string('refund_status')->default('not_requested');
            $table->string('responsibility')->nullable();

            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_returns');
    }
};