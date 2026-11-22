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
        Schema::create('operator_documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained('users')->cascadeOnDelete();
            $table->string('app_id', 30)->index();
            $table->string('name');
            $table->string('filename');
            $table->string('path');
            $table->string('size', 40)->default('0 KB');
            $table->string('type', 20)->default('PDF');
            $table->timestamps();
        });

        Schema::create('route_requests', function (Blueprint $table) {
            $table->id();
            $table->string('code', 30)->unique();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('business');
            $table->string('operator');
            $table->string('lantsa');
            $table->string('route');
            $table->string('port')->default('Surigao City Port');
            $table->string('fare', 40)->default('150');
            $table->string('cargo_fee', 50)->default('25 / item');
            $table->string('type', 40)->default('Passenger & Cargo');
            $table->integer('seats')->default(40);
            $table->text('notes')->nullable();
            $table->string('status', 30)->default('Pending')->index();
            $table->string('operator_status', 30)->default('Active');
            $table->timestamps();
        });

        Schema::create('lantsas', function (Blueprint $table) {
            $table->id();
            $table->string('code', 30)->unique();
            $table->string('lantsa');
            $table->string('operator');
            $table->string('type', 40)->default('Passenger & Cargo');
            $table->string('route');
            $table->string('port')->default('Surigao City Port');
            $table->integer('seats')->default(40);
            $table->string('cargo_limit', 40)->default('60 items');
            $table->integer('fare')->default(150);
            $table->string('status', 30)->default('Active')->index();
            $table->timestamps();
        });

        Schema::create('trips', function (Blueprint $table) {
            $table->id();
            $table->string('code', 30)->unique();
            $table->string('departure', 40);
            $table->string('arrival', 40)->default('12:00 PM');
            $table->string('date', 50);
            $table->string('route');
            $table->string('port')->default('Surigao City Port');
            $table->string('lantsa')->index();
            $table->string('operator');
            $table->integer('capacity')->default(40);
            $table->integer('reserved')->default(0);
            $table->string('seats_left', 40)->default('40 left');
            $table->integer('cargo_count')->default(0);
            $table->string('status', 30)->default('Scheduled')->index();
            $table->string('op_status', 30)->default('Available');
            $table->timestamps();
        });

        Schema::create('manifests', function (Blueprint $table) {
            $table->id();
            $table->string('ref', 40)->unique();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('username', 80)->nullable()->index();
            $table->string('trip_code', 30)->nullable()->index();
            $table->string('name');
            $table->string('contact', 30);
            $table->string('route');
            $table->string('departure', 40)->default('12:00 PM');
            $table->string('date', 50);
            $table->string('lantsa')->index();
            $table->integer('passengers')->default(1);
            $table->integer('cargo_qty')->default(0);
            $table->string('cargo_desc')->default('None');
            $table->integer('total')->default(150);
            $table->boolean('is_waitlist')->default(false)->index();
            $table->boolean('active_for_user')->default(true);
            $table->string('status', 30)->default('Reserved')->index();
            $table->timestamps();
        });

        Schema::create('cargos', function (Blueprint $table) {
            $table->id();
            $table->string('ref', 40)->unique();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('trip_code', 30)->nullable()->index();
            $table->string('sender');
            $table->string('sender_contact', 30);
            $table->string('receiver');
            $table->string('receiver_contact', 30);
            $table->string('items');
            $table->integer('qty')->default(1);
            $table->string('route');
            $table->string('departure', 40)->default('12:00 PM');
            $table->string('lantsa')->index();
            $table->integer('fee')->default(25);
            $table->string('status', 30)->default('Pending')->index();
            $table->timestamps();
        });

        Schema::create('passenger_transactions', function (Blueprint $table) {
            $table->id();
            $table->string('tx_code', 30)->unique();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('username', 80)->nullable()->index();
            $table->string('ref', 40)->index();
            $table->string('category', 50);
            $table->string('type', 30)->default('passenger');
            $table->string('name')->nullable();
            $table->string('contact', 30)->nullable();
            $table->string('sender')->nullable();
            $table->string('sender_contact', 30)->nullable();
            $table->string('receiver')->nullable();
            $table->string('receiver_contact', 30)->nullable();
            $table->string('route');
            $table->string('date', 80);
            $table->string('lantsa');
            $table->integer('passengers')->default(0);
            $table->integer('cargo_qty')->default(0);
            $table->integer('qty')->default(0);
            $table->string('items')->default('None');
            $table->integer('total')->default(0);
            $table->string('status', 30)->default('Reserved');
            $table->timestamps();
        });

        Schema::create('settings', function (Blueprint $table) {
            $table->id();
            $table->string('key', 80)->unique();
            $table->text('value')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('settings');
        Schema::dropIfExists('passenger_transactions');
        Schema::dropIfExists('cargos');
        Schema::dropIfExists('manifests');
        Schema::dropIfExists('trips');
        Schema::dropIfExists('lantsas');
        Schema::dropIfExists('route_requests');
        Schema::dropIfExists('operator_documents');
    }
};
