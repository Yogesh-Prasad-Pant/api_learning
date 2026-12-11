
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_reservations', function (Blueprint $table) {
            $table->id();

            $table->foreignId('checkout_group_id')
                ->constrained()
                ->cascadeOnDelete();

            $table->foreignId('shop_product_id')
                ->constrained('shop_products')
                ->restrictOnDelete();

            $table->unsignedInteger('quantity');

            $table->string('status')->default('active')->index();

            $table->timestamp('expires_at')->index();
            $table->timestamp('released_at')->nullable();
            $table->timestamp('converted_at')->nullable();

            $table->timestamps();

            $table->index(
                ['checkout_group_id', 'shop_product_id'],
                'stock_reservations_group_product_index'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_reservations');
    }
};
