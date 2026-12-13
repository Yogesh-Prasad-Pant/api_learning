<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_items', function (Blueprint $table) {
            $table->decimal('commission_rate', 8, 4)->default(0);
            $table->decimal('commission_amount', 15, 2)->default(0);
        });

        Schema::table('payment_refunds', function (Blueprint $table) {
            $table->foreignId('order_item_id')
                ->nullable()
                ->after('order_id')
                ->constrained('order_items')
                ->nullOnDelete();

            $table->string('responsibility')->nullable();
            $table->string('reference_key')->nullable()->unique();
        });

        Schema::table('delivery_attempts', function (Blueprint $table) {
            $table->string('responsibility')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('delivery_attempts', function (Blueprint $table) {
            $table->dropColumn('responsibility');
        });

        Schema::table('payment_refunds', function (Blueprint $table) {
            $table->dropConstrainedForeignId('order_item_id');
            $table->dropUnique(['reference_key']);
            $table->dropColumn([
                'responsibility',
                'reference_key',
            ]);
        });

        Schema::table('order_items', function (Blueprint $table) {
            $table->dropColumn([
                'commission_rate',
                'commission_amount',
            ]);
        });
    }
};