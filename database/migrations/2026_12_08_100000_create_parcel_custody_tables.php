<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Sorting facilities, QR waybills and the parcel custody ledger.
 * Additive only: existing shipments keep the direct flow and receive a waybill token.
 */
return new class extends Migration
{
    /**
     * Every step checks what already exists, so a run interrupted part-way (MySQL cannot roll back DDL)
     * can be resumed without dropping anything.
     */
    public function up(): void
    {
        if (! Schema::hasTable('sorting_facilities')) {
            Schema::create('sorting_facilities', function (Blueprint $table) {
                $table->id();
                $table->string('name');
                $table->string('code', 20)->unique();
                $table->string('phone', 30)->nullable();
                $table->string('street')->nullable();
                $table->string('barangay')->nullable();
                $table->string('city')->nullable();
                $table->string('province')->nullable();
                $table->boolean('is_active')->default(true)->index();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('sorting_facility_user')) {
            Schema::create('sorting_facility_user', function (Blueprint $table) {
                $table->id();
                $table->foreignId('sorting_facility_id')->constrained()->cascadeOnDelete();
                $table->foreignId('user_id')->constrained()->cascadeOnDelete();
                $table->timestamps();
                $table->unique(['sorting_facility_id', 'user_id']);
            });
        }

        if (! Schema::hasColumn('shipments', 'waybill_token')) {
            Schema::table('shipments', function (Blueprint $table) {
                $table->string('waybill_token', 64)->nullable()->unique()->after('tracking_number');
                $table->string('flow', 10)->default('direct')->after('status');
                $table->foreignId('sorting_facility_id')->nullable()->after('logistics_partner_id')->constrained()->restrictOnDelete();
                $table->foreignId('pickup_partner_id')->nullable()->after('sorting_facility_id')->constrained('logistics_partners')->restrictOnDelete();
                $table->nullableMorphs('custodian');
                $table->timestamp('received_at_facility_at')->nullable()->after('picked_up_at');
            });
        }

        if (! Schema::hasTable('parcel_custody_transfers')) {
            Schema::create('parcel_custody_transfers', function (Blueprint $table) {
                $table->id();
                $table->foreignId('shipment_id')->constrained()->restrictOnDelete();
                $table->string('stage', 40);
                $table->nullableMorphs('from_custodian', 'pct_from_custodian_index');
                $table->nullableMorphs('to_custodian', 'pct_to_custodian_index');
                $table->foreignId('scanned_by')->nullable();
                $table->string('method', 10)->default('scan');
                $table->decimal('lat', 10, 7)->nullable();
                $table->decimal('lng', 10, 7)->nullable();
                $table->string('note')->nullable();
                $table->timestamp('scanned_at');
                $table->timestamps();
            });
        }

        // Indexes and keys that an interrupted first run may not have reached.
        $indexes = array_column(Schema::getIndexes('parcel_custody_transfers'), 'name');
        $foreignKeys = array_column(Schema::getForeignKeys('parcel_custody_transfers'), 'name');

        Schema::table('parcel_custody_transfers', function (Blueprint $table) use ($indexes, $foreignKeys) {
            if (! in_array('pct_from_custodian_index', $indexes, true)) {
                $table->index(['from_custodian_type', 'from_custodian_id'], 'pct_from_custodian_index');
            }
            if (! in_array('pct_to_custodian_index', $indexes, true)) {
                $table->index(['to_custodian_type', 'to_custodian_id'], 'pct_to_custodian_index');
            }
            if (! in_array('pct_shipment_scanned_index', $indexes, true)) {
                $table->index(['shipment_id', 'scanned_at'], 'pct_shipment_scanned_index');
            }
            if (! in_array('pct_scanned_by_foreign', $foreignKeys, true)) {
                $table->foreign('scanned_by', 'pct_scanned_by_foreign')->references('id')->on('users')->nullOnDelete();
            }
        });

        // Give every existing parcel a waybill token so its QR code can be printed.
        DB::table('shipments')->whereNull('waybill_token')->orderBy('id')->chunkById(200, function ($shipments) {
            foreach ($shipments as $shipment) {
                DB::table('shipments')->where('id', $shipment->id)->update(['waybill_token' => Str::random(40)]);
            }
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('parcel_custody_transfers');

        Schema::table('shipments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('pickup_partner_id');
            $table->dropConstrainedForeignId('sorting_facility_id');
            $table->dropMorphs('custodian');
            $table->dropUnique(['waybill_token']);
            $table->dropColumn(['waybill_token', 'flow', 'received_at_facility_at']);
        });

        Schema::dropIfExists('sorting_facility_user');
        Schema::dropIfExists('sorting_facilities');
    }
};
