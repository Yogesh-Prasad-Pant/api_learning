<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->string('fulfillment_status')->default('pending')->index();
            $table->timestamp('fulfillment_completed_at')->nullable();
            $table->decimal('cod_collectible_amount', 15, 2)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn([
                'fulfillment_status',
                'fulfillment_completed_at',
                'cod_collectible_amount',
            ]);
        });
    }
};