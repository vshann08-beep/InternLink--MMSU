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
        Schema::table('rfid_registrations', function (Blueprint $table) {
            // Make rfid_tag nullable to allow creating records before RFID is assigned
            $table->string('rfid_tag')->nullable()->change();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('rfid_registrations', function (Blueprint $table) {
            $table->string('rfid_tag')->nullable(false)->change();
        });
    }
};
