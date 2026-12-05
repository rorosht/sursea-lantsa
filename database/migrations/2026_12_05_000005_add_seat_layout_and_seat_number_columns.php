<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('trips', function (Blueprint $table) {
            if (! Schema::hasColumn('trips', 'left_rows')) {
                $table->unsignedSmallInteger('left_rows')->default(5)->after('capacity');
            }
            if (! Schema::hasColumn('trips', 'left_cols')) {
                $table->unsignedSmallInteger('left_cols')->default(4)->after('left_rows');
            }
            if (! Schema::hasColumn('trips', 'right_rows')) {
                $table->unsignedSmallInteger('right_rows')->default(5)->after('left_cols');
            }
            if (! Schema::hasColumn('trips', 'right_cols')) {
                $table->unsignedSmallInteger('right_cols')->default(4)->after('right_rows');
            }
        });

        Schema::table('manifests', function (Blueprint $table) {
            if (! Schema::hasColumn('manifests', 'seat_number')) {
                $table->string('seat_number', 120)->nullable()->after('passengers');
            }
        });
    }

    public function down(): void
    {
        Schema::table('trips', function (Blueprint $table) {
            foreach (['left_rows', 'left_cols', 'right_rows', 'right_cols'] as $col) {
                if (Schema::hasColumn('trips', $col)) {
                    $table->dropColumn($col);
                }
            }
        });

        Schema::table('manifests', function (Blueprint $table) {
            if (Schema::hasColumn('manifests', 'seat_number')) {
                $table->dropColumn('seat_number');
            }
        });
    }
};
