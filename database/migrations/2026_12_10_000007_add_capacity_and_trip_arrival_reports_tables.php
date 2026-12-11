<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('route_requests', function (Blueprint $table) {
            $table->integer('cargo_capacity')->default(50)->after('seats');
        });

        Schema::table('trips', function (Blueprint $table) {
            $table->integer('cargo_capacity')->default(50)->after('cargo_count');
        });

        Schema::table('manifests', function (Blueprint $table) {
            $table->timestamp('archived_at')->nullable()->index()->after('status');
        });

        Schema::table('cargos', function (Blueprint $table) {
            $table->timestamp('archived_at')->nullable()->index()->after('status');
        });

        Schema::create('trip_reports', function (Blueprint $table) {
            $table->id();
            $table->string('trip_code', 30)->unique();
            $table->string('lantsa')->index();
            $table->string('operator');
            $table->string('route');
            $table->string('port')->nullable();
            $table->string('date', 50);
            $table->string('departure', 40);
            $table->string('arrival', 40)->nullable();
            $table->integer('seat_capacity')->default(0);
            $table->integer('cargo_capacity')->default(0);
            $table->integer('passengers_count')->default(0);
            $table->integer('checked_in_passengers')->default(0);
            $table->integer('passenger_revenue')->default(0);
            $table->integer('cargo_items')->default(0);
            $table->integer('cargo_revenue')->default(0);
            $table->integer('gross_revenue')->default(0);
            $table->string('status', 30)->default('Arrived')->index();
            $table->json('passenger_records')->nullable();
            $table->json('cargo_records')->nullable();
            $table->timestamp('arrived_at')->nullable()->index();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('trip_reports');

        Schema::table('cargos', function (Blueprint $table) {
            $table->dropIndex(['archived_at']);
            $table->dropColumn('archived_at');
        });

        Schema::table('manifests', function (Blueprint $table) {
            $table->dropIndex(['archived_at']);
            $table->dropColumn('archived_at');
        });

        Schema::table('trips', function (Blueprint $table) {
            $table->dropColumn('cargo_capacity');
        });

        Schema::table('route_requests', function (Blueprint $table) {
            $table->dropColumn('cargo_capacity');
        });
    }
};
