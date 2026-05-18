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
        Schema::create('notifications', function (Blueprint $table) {
            $table->id();
            $table->string('student_id');
            $table->string('title');
            $table->text('message');
            $table->enum('type', ['application_accepted', 'application_rejected', 'general', 'company_recommendation', 'recommendation_accepted', 'recommendation_rejected'])->default('general');
            $table->boolean('is_read')->default(false);
            $table->morphs('notifiable'); // For polymorphic relationships
            $table->timestamps();
            
            $table->index('student_id');
            $table->index('is_read');
            $table->index('type');
        });
    }

    /**
     * Reverse the migrations.
     *
     * @return void
     */
    public function down()
    {
        Schema::dropIfExists('notifications');
    }
};
