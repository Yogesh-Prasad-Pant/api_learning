<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_items', function (Blueprint $table) {
            $table->unsignedInteger('delivery_failure_quantity')->default(0);
            $table->text('delivery_failure_reason')->nullable();
            $table->string('delivery_failure_responsibility')->nullable();
            $table->string('delivery_failure_status')->default('none');
        });

        Schema::table('order_return_items', function (Blueprint $table) {
            $table->string('responsibility')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('order_return_items', function (Blueprint $table) {
            $table->dropColumn('responsibility');
        });

        Schema::table('order_items', function (Blueprint $table) {
            $table->dropColumn([
                'delivery_failure_quantity',
                'delivery_failure_reason',
                'delivery_failure_responsibility',
                'delivery_failure_status',
            ]);
        });
    }
};
