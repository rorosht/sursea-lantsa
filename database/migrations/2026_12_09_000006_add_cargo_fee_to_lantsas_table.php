<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lantsas', function (Blueprint $table) {
            if (! Schema::hasColumn('lantsas', 'cargo_fee')) {
                $table->integer('cargo_fee')->default(25)->after('fare');
            }
        });
    }

    public function down(): void
    {
        Schema::table('lantsas', function (Blueprint $table) {
            if (Schema::hasColumn('lantsas', 'cargo_fee')) {
                $table->dropColumn('cargo_fee');
            }
        });
    }
};
