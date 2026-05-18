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
        Schema::table('companies', function (Blueprint $table) {
            if (!Schema::hasColumn('companies', 'total_slots')) {
                $table->integer('total_slots')->default(0)->after('description');
            }
            if (!Schema::hasColumn('companies', 'filled_slots')) {
                $table->integer('filled_slots')->default(0)->after('total_slots');
            }
            if (!Schema::hasColumn('companies', 'available_slots')) {
                $table->integer('available_slots')->default(0)->after('filled_slots');
            }
            if (!Schema::hasColumn('companies', 'is_full')) {
                $table->boolean('is_full')->default(false)->after('available_slots');
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->dropColumn(['total_slots', 'filled_slots', 'available_slots', 'is_full']);
        });
    }
};
