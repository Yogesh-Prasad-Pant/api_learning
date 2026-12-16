<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('payment_refunds', function (Blueprint $table) {
            $table->foreignId('reviewed_by_admin_id')
                ->nullable()
                ->after('responsibility')
                ->constrained('admins')
                ->nullOnDelete();

            $table->text('admin_note')->nullable()
                ->after('gateway_response');
        });
    }

    public function down(): void
    {
        Schema::table('payment_refunds', function (Blueprint $table) {
            $table->dropConstrainedForeignId('reviewed_by_admin_id');
            $table->dropColumn('admin_note');
        });
    }
};
