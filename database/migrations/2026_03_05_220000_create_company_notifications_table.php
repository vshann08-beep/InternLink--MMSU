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
        Schema::create('company_notifications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->onDelete('cascade');
            $table->string('title');
            $table->text('message');
            $table->string('type')->default('general'); // application_accepted, new_intern, general
            $table->boolean('is_read')->default(false);
            $table->string('notifiable_type')->nullable(); // Application::class, etc.
            $table->unsignedBigInteger('notifiable_id')->nullable();
            $table->json('metadata')->nullable(); // Additional data like student_name, position, etc.
            $table->timestamps();

            // Index for faster queries
            $table->index(['company_id', 'is_read']);
            $table->index(['company_id', 'created_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('company_notifications');
    }
};
