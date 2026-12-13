<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('reservations')) {
            return;
        }

        Schema::table('reservations', function (Blueprint $table) {
            if (!Schema::hasColumn('reservations', 'no')) {
                $table->unsignedBigInteger('no')->nullable()->unique()->after('id');
            }
            if (!Schema::hasColumn('reservations', 'address_id')) {
                $table->unsignedBigInteger('address_id')->nullable()->after('customer_id');
            }
            if (!Schema::hasColumn('reservations', 'delivery_area_id')) {
                $table->unsignedBigInteger('delivery_area_id')->nullable()->after('location_id');
            }
            if (!Schema::hasColumn('reservations', 'area')) {
                $table->string('area', 120)->nullable()->after('delivery_area_id');
            }
            if (!Schema::hasColumn('reservations', 'scheduled_for')) {
                $table->date('scheduled_for')->nullable()->after('reservation_date');
            }
            if (!Schema::hasColumn('reservations', 'customer_name')) {
                $table->string('customer_name', 120)->nullable()->after('pay_method');
            }
            if (!Schema::hasColumn('reservations', 'customer_phone')) {
                $table->string('customer_phone', 30)->nullable()->after('customer_name');
            }
            if (!Schema::hasColumn('reservations', 'customer_address')) {
                $table->string('customer_address', 255)->nullable()->after('customer_phone');
            }
            if (!Schema::hasColumn('reservations', 'notes')) {
                $table->text('notes')->nullable()->after('note');
            }
            if (!Schema::hasColumn('reservations', 'confirmed_by')) {
                $table->char('confirmed_by', 36)->nullable()->after('created_by');
            }
            if (!Schema::hasColumn('reservations', 'confirmed_at')) {
                $table->timestamp('confirmed_at')->nullable()->after('confirmed_by');
            }
            if (!Schema::hasColumn('reservations', 'online_order_id')) {
                $table->unsignedBigInteger('online_order_id')->nullable()->after('converted_order_id');
            }
        });
    }

    public function down(): void
    {
        // Non-destructive: keep columns.
    }
};
