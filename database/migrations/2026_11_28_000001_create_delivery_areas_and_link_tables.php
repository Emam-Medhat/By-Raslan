<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('delivery_areas')) {
            Schema::create('delivery_areas', function (Blueprint $table) {
                $table->id();
                $table->string('name', 120);
                $table->string('name_norm', 140)->unique();
                $table->string('location_id', 64);
                $table->decimal('delivery_fee', 12, 2)->default(0);
                $table->boolean('active')->default(true);
                $table->unsignedInteger('sort')->default(0);
                $table->text('notes')->nullable();
                $table->timestamps();

                $table->foreign('location_id')->references('id')->on('locations')->cascadeOnDelete();
                $table->index(['active', 'sort']);
                $table->index('location_id');
            });
        }

        if (Schema::hasTable('customer_addresses')) {
            Schema::table('customer_addresses', function (Blueprint $table) {
                if (! Schema::hasColumn('customer_addresses', 'delivery_area_id')) {
                    $table->foreignId('delivery_area_id')->nullable()->after('area')->constrained('delivery_areas')->nullOnDelete();
                }
            });
        }

        if (Schema::hasTable('reservations')) {
            Schema::table('reservations', function (Blueprint $table) {
                if (! Schema::hasColumn('reservations', 'no')) { $table->unsignedBigInteger('no')->nullable()->after('id'); }
                if (! Schema::hasColumn('reservations', 'customer_name')) { $table->string('customer_name')->nullable(); }
                if (! Schema::hasColumn('reservations', 'customer_phone')) { $table->string('customer_phone', 32)->nullable(); }
                if (! Schema::hasColumn('reservations', 'customer_address')) { $table->string('customer_address')->nullable(); }
                if (! Schema::hasColumn('reservations', 'area')) { $table->string('area', 120)->nullable(); }
                if (! Schema::hasColumn('reservations', 'delivery_area_id')) { $table->foreignId('delivery_area_id')->nullable()->constrained('delivery_areas')->nullOnDelete(); }
                if (! Schema::hasColumn('reservations', 'address_id')) { $table->unsignedBigInteger('address_id')->nullable(); }
                if (! Schema::hasColumn('reservations', 'scheduled_for')) { $table->date('scheduled_for')->nullable(); }
                if (! Schema::hasColumn('reservations', 'notes')) { $table->text('notes')->nullable(); }
                if (! Schema::hasColumn('reservations', 'delivery_fee')) { $table->decimal('delivery_fee', 12, 2)->default(0); }
                if (! Schema::hasColumn('reservations', 'pay_method')) { $table->string('pay_method', 20)->default('cash'); }
                if (! Schema::hasColumn('reservations', 'confirmed_by')) { $table->char('confirmed_by', 36)->nullable(); }
                if (! Schema::hasColumn('reservations', 'confirmed_at')) { $table->timestamp('confirmed_at')->nullable(); }
                if (! Schema::hasColumn('reservations', 'online_order_id')) { $table->unsignedBigInteger('online_order_id')->nullable(); }
                if (! Schema::hasColumn('reservations', 'converted_order_id')) { $table->unsignedBigInteger('converted_order_id')->nullable(); }
                if (! Schema::hasColumn('reservations', 'converted_at')) { $table->timestamp('converted_at')->nullable(); }
            });
            // Backfill reservation_date <-> scheduled_for
            if (Schema::hasColumn('reservations', 'reservation_date') && Schema::hasColumn('reservations', 'scheduled_for')) {
                DB::table('reservations')->whereNull('scheduled_for')->whereNotNull('reservation_date')->update(['scheduled_for' => DB::raw('reservation_date')]);
                DB::table('reservations')->whereNull('reservation_date')->whereNotNull('scheduled_for')->update(['reservation_date' => DB::raw('scheduled_for')]);
            }
            if (Schema::hasColumn('reservations', 'note') && Schema::hasColumn('reservations', 'notes')) {
                DB::table('reservations')->whereNull('notes')->whereNotNull('note')->update(['notes' => DB::raw('note')]);
                DB::table('reservations')->whereNull('note')->whereNotNull('notes')->update(['note' => DB::raw('notes')]);
            }
        }

        if (Schema::hasTable('reservation_lines')) {
            Schema::table('reservation_lines', function (Blueprint $table) {
                if (! Schema::hasColumn('reservation_lines', 'line')) {
                    $table->unsignedInteger('line')->nullable()->after('reservation_id');
                }
                if (! Schema::hasColumn('reservation_lines', 'unit_price')) {
                    $table->decimal('unit_price', 12, 2)->nullable()->after('qty');
                }
            });
        }

        if (Schema::hasTable('online_orders')) {
            Schema::table('online_orders', function (Blueprint $table) {
                if (! Schema::hasColumn('online_orders', 'delivery_area_id')) {
                    $table->foreignId('delivery_area_id')->nullable()->after('address_id')->constrained('delivery_areas')->nullOnDelete();
                }
                if (! Schema::hasColumn('online_orders', 'area')) {
                    $table->string('area', 120)->nullable()->after('delivery_area_id');
                }
            });
        }

        // Backfill delivery areas from existing customer_addresses.
        $rows = DB::table('customer_addresses')
            ->whereNotNull('area')
            ->where('area', '!=', '')
            ->select('area', 'location_id')
            ->get();

        $seen = [];
        foreach ($rows as $row) {
            $name = trim((string) $row->area);
            $norm = $this->norm($name);
            $locationId = $row->location_id ?: null;
            if ($norm === '' || $locationId === null) {
                continue;
            }
            if (isset($seen[$norm])) {
                continue;
            }
            $exists = DB::table('delivery_areas')->where('name_norm', $norm)->exists();
            if ($exists) {
                $seen[$norm] = true;
                continue;
            }
            $fee = DB::table('settings')->where('key', 'online.delivery_fee')->value('value');
            $fees = is_string($fee) ? (json_decode($fee, true) ?: []) : [];
            $deliveryFee = (float) ($fees[$locationId] ?? 0);
            DB::table('delivery_areas')->insert([
                'name' => $name,
                'name_norm' => $norm,
                'location_id' => $locationId,
                'delivery_fee' => $deliveryFee,
                'active' => true,
                'sort' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $seen[$norm] = true;
        }

        // Link customer_addresses to delivery_areas
        $areas = DB::table('delivery_areas')->get(['id', 'name_norm', 'location_id']);
        foreach ($areas as $area) {
            DB::table('customer_addresses')
                ->whereNull('delivery_area_id')
                ->whereNotNull('area')
                ->whereRaw('LOWER(TRIM(area)) = ?', [mb_strtolower($area->name_norm)])
                ->update(['delivery_area_id' => $area->id, 'location_id' => DB::raw("COALESCE(location_id, '".$area->location_id."')")]);
        }

        // Backfill reservations: copy delivery_fee/pay_method from notes if missing? no. set converted_order_id from online_order_id
        if (Schema::hasColumn('reservations', 'converted_order_id') && Schema::hasColumn('reservations', 'online_order_id')) {
            DB::table('reservations')->whereNull('converted_order_id')->whereNotNull('online_order_id')->update([
                'converted_order_id' => DB::raw('online_order_id'),
            ]);
        }

        // Backfill reservation lines line numbers
        if (Schema::hasColumn('reservation_lines', 'line')) {
            $groups = DB::table('reservation_lines')->whereNull('line')->select('reservation_id')->distinct()->pluck('reservation_id');
            foreach ($groups as $rid) {
                $lines = DB::table('reservation_lines')->where('reservation_id', $rid)->orderBy('id')->get(['id']);
                $i = 0;
                foreach ($lines as $l) { $i++; DB::table('reservation_lines')->where('id', $l->id)->update(['line' => $i]); }
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('online_orders') && Schema::hasColumn('online_orders', 'delivery_area_id')) {
            Schema::table('online_orders', function (Blueprint $table) { $table->dropConstrainedForeignId('delivery_area_id'); });
        }
        if (Schema::hasTable('reservations') && Schema::hasColumn('reservations', 'delivery_area_id')) {
            Schema::table('reservations', function (Blueprint $table) { $table->dropConstrainedForeignId('delivery_area_id'); });
        }
        if (Schema::hasTable('customer_addresses') && Schema::hasColumn('customer_addresses', 'delivery_area_id')) {
            Schema::table('customer_addresses', function (Blueprint $table) { $table->dropConstrainedForeignId('delivery_area_id'); });
        }
        Schema::dropIfExists('delivery_areas');
    }

    private function norm(string $name): string
    {
        $n = preg_replace('/\s+/u', ' ', trim(mb_strtolower($name)));
        return $n ?? trim(mb_strtolower($name));
    }
};
