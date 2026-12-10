<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('items')) {
            Schema::table('items', function (Blueprint $table) {
                if (!Schema::hasColumn('items', 'shelf_days')) {
                    $table->unsignedInteger('shelf_days')->nullable()->after('scale_plu');
                }
                if (!Schema::hasColumn('items', 'sold_by')) {
                    $table->string('sold_by', 20)->default('weight')->after('unit'); // weight|piece
                }
                // tags/also_families already exist as json in catalog migration
            });
        }
        if (Schema::hasTable('families')) {
            Schema::table('families', function (Blueprint $table) {
                if (!Schema::hasColumn('families', 'parent_id')) {
                    $table->unsignedBigInteger('parent_id')->nullable()->after('id');
                }
                if (!Schema::hasColumn('families', 'tag')) {
                    $table->string('tag', 60)->nullable()->after('name');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('items')) {
            Schema::table('items', function (Blueprint $table) {
                if (Schema::hasColumn('items', 'shelf_days')) $table->dropColumn('shelf_days');
                if (Schema::hasColumn('items', 'sold_by')) $table->dropColumn('sold_by');
            });
        }
        if (Schema::hasTable('families')) {
            Schema::table('families', function (Blueprint $table) {
                if (Schema::hasColumn('families', 'parent_id')) $table->dropColumn('parent_id');
                if (Schema::hasColumn('families', 'tag')) $table->dropColumn('tag');
            });
        }
    }
};
