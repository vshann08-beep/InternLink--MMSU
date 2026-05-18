<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * @return void
     */
    public function up()
    {
        Schema::create('hti_to_coordinator_files', function (Blueprint $table) {
            $table->id();
            $table->string('hti_user_id');
            $table->string('coordinator_id');
            $table->string('student_id');
            $table->unsignedBigInteger('company_id')->nullable();
            $table->string('file_name');
            $table->string('original_name');
            $table->string('file_path');
            $table->string('file_type', 50);
            $table->integer('file_size');
            $table->text('description')->nullable();
            $table->string('evaluation_type', 50)->nullable();
            $table->date('period_start')->nullable();
            $table->date('period_end')->nullable();
            $table->string('status', 20)->default('active');
            $table->boolean('is_read')->default(false);
            $table->timestamp('read_at')->nullable();
            $table->timestamps();

            $table->index('hti_user_id');
            $table->index('coordinator_id');
            $table->index('student_id');
            $table->index('company_id');
            $table->index('status');
            $table->index('is_read');
            $table->index('evaluation_type');
        });
    }

    /**
     * Reverse the migrations.
     *
     * @return void
     */
    public function down()
    {
        Schema::dropIfExists('hti_to_coordinator_files');
    }
};
