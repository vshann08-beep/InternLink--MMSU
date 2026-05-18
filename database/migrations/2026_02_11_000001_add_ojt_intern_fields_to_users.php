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
        Schema::table('users', function (Blueprint $table) {
            $table->string('user_type')->default('student')->after('role'); // 'student', 'ojt', 'intern'
            $table->string('ojt_intern_id')->nullable()->unique()->after('user_type'); // Unique ID for OJT/Interns
            $table->string('department')->nullable()->after('ojt_intern_id');
            $table->string('course')->nullable()->after('department');
            $table->string('phone')->nullable()->after('course');
            $table->text('address')->nullable()->after('phone');
            $table->date('start_date')->nullable()->after('address');
            $table->date('end_date')->nullable()->after('start_date');
            $table->string('supervisor_name')->nullable()->after('end_date');
            $table->string('supervisor_contact')->nullable()->after('supervisor_name');
            $table->boolean('is_active')->default(true)->after('supervisor_contact');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn([
                'user_type',
                'ojt_intern_id',
                'department',
                'course',
                'phone',
                'address',
                'start_date',
                'end_date',
                'supervisor_name',
                'supervisor_contact',
                'is_active'
            ]);
        });
    }
};
