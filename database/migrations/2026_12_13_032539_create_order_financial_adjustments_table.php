<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('order_financial_adjustments', function (Blueprint $table) {
            $table->id();

            $table->foreignId('order_id')
                ->constrained()
                ->restrictOnDelete();

            $table->foreignId('order_item_id')
                ->constrained()
                ->restrictOnDelete();

            $table->string('reference_key')->unique();
            $table->unsignedInteger('quantity');

            $table->decimal('amount', 15, 2);
            $table->decimal('commission_reduction', 15, 2)->default(0);
            $table->decimal('vendor_reduction', 15, 2)->default(0);
            $table->decimal('cod_reduction', 15, 2)->default(0);

            $table->string('responsibility');
            $table->string('reason');

            $table->timestamps();

            $table->index(['order_id', 'order_item_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_financial_adjustments');
    }
};
