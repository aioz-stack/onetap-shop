<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The customer-paid admin fee (5.61% of the product total by default), stored per order so history never drifts.
     * Orders placed before this migration keep a zero admin fee, which matches what those customers paid.
     */
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->decimal('admin_fee_total', 14, 2)->default(0)->after('items_subtotal');
        });

        Schema::table('seller_orders', function (Blueprint $table) {
            $table->decimal('admin_fee_rate', 5, 2)->default(0)->after('items_subtotal');
            $table->decimal('admin_fee', 14, 2)->default(0)->after('admin_fee_rate');
        });

        Schema::table('refunds', function (Blueprint $table) {
            $table->decimal('items_amount', 14, 2)->nullable()->after('evidence');
            $table->decimal('admin_fee', 14, 2)->default(0)->after('items_amount');
        });
    }

    public function down(): void
    {
        Schema::table('refunds', function (Blueprint $table) {
            $table->dropColumn(['items_amount', 'admin_fee']);
        });

        Schema::table('seller_orders', function (Blueprint $table) {
            $table->dropColumn(['admin_fee_rate', 'admin_fee']);
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn('admin_fee_total');
        });
    }
};
