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
        Schema::create('reports', function (Blueprint $table) {
            $table->id();
            $table->string('title');
            $table->string('type'); // summary, students, companies, analytics, attendance, custom
            $table->unsignedBigInteger('generated_by');
            $table->string('generated_by_type'); // hti, coordinator, admin
            $table->unsignedBigInteger('company_id')->nullable();
            $table->string('department')->nullable();
            $table->json('parameters')->nullable();
            $table->longText('data')->nullable();
            $table->string('file_url')->nullable();
            $table->unsignedInteger('file_size')->nullable();
            $table->date('start_date')->nullable();
            $table->date('end_date')->nullable();
            $table->boolean('is_public')->default(true);
            $table->boolean('synced_to_coordinators')->default(false);
            $table->timestamp('synced_at')->nullable();
            $table->timestamps();

            // Indexes for optimized queries
            $table->index(['company_id', 'type']);
            $table->index(['generated_by_type', 'company_id']);
            $table->index(['synced_to_coordinators', 'is_public']);
            $table->index(['department', 'synced_to_coordinators']);
            $table->index(['type', 'created_at']);
            
            // Foreign key
            $table->foreign('company_id')
                  ->references('id')
                  ->on('companies')
                  ->onDelete('set null');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('reports');
    }
};
