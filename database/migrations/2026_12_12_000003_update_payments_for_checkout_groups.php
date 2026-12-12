<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropForeign(['order_id']);
            $table->foreignId('order_id')->nullable()->change();

            $table->foreignId('checkout_group_id')
                ->nullable()
                ->after('order_id')
                ->constrained('checkout_groups')
                ->nullOnDelete();

            $table->string('gateway_reference')->nullable()->unique();
        });

        Schema::table('payments', function (Blueprint $table) {
            $table->foreign('order_id')
                ->references('id')->on('orders')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropForeign(['order_id']);
            $table->dropForeign(['checkout_group_id']);
            $table->dropUnique(['gateway_reference']);
            $table->dropColumn(['checkout_group_id', 'gateway_reference']);
            $table->foreignId('order_id')->nullable(false)->change();
            $table->foreign('order_id')->references('id')->on('orders')->cascadeOnDelete();
        });
    }
};
