<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('reviews', function (Blueprint $table) {
            $table->dropIndex('reviews_shop_id_status_index');
            $table->dropIndex('reviews_product_id_status_index');
            $table->dropIndex('reviews_status_index');

            $table->index(
                ['shop_id', 'product_id', 'status', 'created_at'],
                'reviews_shop_product_status_created_index'
            );

            $table->index(
                ['product_id', 'status', 'created_at'],
                'reviews_product_status_created_index'
            );

            $table->index(
                ['user_id', 'created_at'],
                'reviews_user_created_index'
            );

            $table->index(
                ['status', 'created_at'],
                'reviews_status_created_index'
            );
        });

        Schema::table('review_reports', function (Blueprint $table) {
            $table->dropIndex('review_reports_status_index');

            $table->index(
                ['status', 'created_at'],
                'review_reports_status_created_index'
            );
        });
    }

    public function down(): void
    {
        Schema::table('reviews', function (Blueprint $table) {
            $table->dropIndex('reviews_shop_product_status_created_index');
            $table->dropIndex('reviews_product_status_created_index');
            $table->dropIndex('reviews_user_created_index');
            $table->dropIndex('reviews_status_created_index');

            $table->index(['shop_id', 'status']);
            $table->index(['product_id', 'status']);
            $table->index('status');
        });

        Schema::table('review_reports', function (Blueprint $table) {
            $table->dropIndex('review_reports_status_created_index');
            $table->index('status');
        });
    }
};
