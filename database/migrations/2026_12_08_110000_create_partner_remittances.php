<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Second level of COD settlement: logistics partner → marketplace admin.
 * Rider remittances get a printable reference. Additive and resumable.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('rider_remittances', 'reference')) {
            Schema::table('rider_remittances', function (Blueprint $table) {
                $table->string('reference', 30)->nullable()->unique()->after('id');
            });
        }

        DB::table('rider_remittances')->whereNull('reference')->orderBy('id')->each(function ($row) {
            DB::table('rider_remittances')->where('id', $row->id)->update(['reference' => 'RR-'.str_pad((string) $row->id, 6, '0', STR_PAD_LEFT)]);
        });

        if (! Schema::hasTable('partner_remittances')) {
            Schema::create('partner_remittances', function (Blueprint $table) {
                $table->id();
                $table->string('reference', 30)->unique();
                $table->foreignId('logistics_partner_id')->constrained()->restrictOnDelete();
                $table->date('remittance_date');
                $table->decimal('expected_amount', 14, 2);
                $table->decimal('remitted_amount', 14, 2);
                $table->decimal('discrepancy', 14, 2)->default(0);
                $table->string('status', 20)->default('submitted')->index();
                $table->foreignId('submitted_by')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('confirmed_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('confirmed_at')->nullable();
                $table->text('notes')->nullable();
                $table->timestamps();
                $table->index(['logistics_partner_id', 'remittance_date'], 'partner_remittances_partner_date_index');
            });
        }

        if (! Schema::hasColumn('rider_collections', 'partner_remittance_id')) {
            Schema::table('rider_collections', function (Blueprint $table) {
                $table->foreignId('partner_remittance_id')->nullable()->after('rider_remittance_id');
                $table->timestamp('settled_at')->nullable()->after('collected_at');
                $table->foreign('partner_remittance_id', 'rc_partner_remittance_foreign')->references('id')->on('partner_remittances')->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        Schema::table('rider_collections', function (Blueprint $table) {
            $table->dropForeign('rc_partner_remittance_foreign');
            $table->dropColumn(['partner_remittance_id', 'settled_at']);
        });
        Schema::dropIfExists('partner_remittances');
        Schema::table('rider_remittances', function (Blueprint $table) {
            $table->dropUnique(['reference']);
            $table->dropColumn('reference');
        });
    }
};
