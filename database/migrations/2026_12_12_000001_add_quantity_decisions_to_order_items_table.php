<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_items', function (Blueprint $table) {
            $table->unsignedInteger('accepted_quantity')->default(0);
            $table->unsignedInteger('rejected_quantity')->default(0);
            $table->string('status')->default('pending');
            $table->text('rejection_reason')->nullable();
        });

        // Preserve existing order-item history.
        DB::table('order_items')->update([
            'accepted_quantity' => DB::raw('quantity'),
            'status' => 'accepted',
        ]);
    }

    public function down(): void
    {
        Schema::table('order_items', function (Blueprint $table) {
            $table->dropColumn([
                'accepted_quantity',
                'rejected_quantity',
                'status',
                'rejection_reason',
            ]);
        });
    }
};
