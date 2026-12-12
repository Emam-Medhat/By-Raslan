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
                if (! Schema::hasColumn('items', 'arm')) {
                    $table->string('arm', 40)->nullable()->after('kind'); // rostos|market|oricci
                }
            });
        }

        if (Schema::hasTable('families')) {
            Schema::table('families', function (Blueprint $table) {
                if (! Schema::hasColumn('families', 'arm')) {
                    $table->string('arm', 40)->nullable()->after('tag'); // rostos|market|oricci
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('items')) {
            Schema::table('items', function (Blueprint $table) {
                if (Schema::hasColumn('items', 'arm')) {
                    $table->dropColumn('arm');
                }
            });
        }
        if (Schema::hasTable('families')) {
            Schema::table('families', function (Blueprint $table) {
                if (Schema::hasColumn('families', 'arm')) {
                    $table->dropColumn('arm');
                }
            });
        }
    }
};
