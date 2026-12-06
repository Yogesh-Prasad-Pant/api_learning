
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shop_products', function (Blueprint $table) {
            $table->string('shop_sku', 100)->nullable()->after('product_id');
            $table->unique(['shop_id', 'shop_sku']);
        });

        Schema::table('order_items', function (Blueprint $table) {
            $table->renameColumn('product_sku', 'shop_sku');
            $table->string('global_sku')->nullable()->after('shop_sku');
        });
    }

    public function down(): void
    {
        Schema::table('order_items', function (Blueprint $table) {
            $table->dropColumn('global_sku');
            $table->renameColumn('shop_sku', 'product_sku');
        });

        Schema::table('shop_products', function (Blueprint $table) {
            $table->dropUnique(['shop_id', 'shop_sku']);
            $table->dropColumn('shop_sku');
        });
    }
};
