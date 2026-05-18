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
        Schema::create('rfid_registrations', function (Blueprint $table) {
            $table->id();
            
            // Student relationship
            $table->foreignId('user_id')->constrained('users')->onDelete('cascade');
            $table->string('student_id')->index();
            $table->string('student_name');
            
            // RFID Information (nullable - can be assigned later)
            $table->string('rfid_tag')->nullable()->unique();
            $table->timestamp('rfid_registered_at')->nullable();
            
            // Company relationship (when student gets accepted to a company)
            $table->foreignId('company_id')->nullable()->constrained('companies')->onDelete('set null');
            $table->string('company_name')->nullable();
            
            // Application relationship (the accepted application that linked this RFID to company)
            $table->foreignId('application_id')->nullable()->constrained('company_applications')->onDelete('set null');
            
            // Registration status
            $table->enum('status', ['registered', 'linked_to_company', 'inactive'])->default('registered');
            
            // Metadata
            $table->json('metadata')->nullable();
            
            // Who registered this RFID
            $table->foreignId('registered_by')->nullable()->constrained('users')->onDelete('set null');
            
            $table->timestamps();
            
            // Indexes for performance
            $table->index(['user_id', 'status']);
            $table->index(['company_id', 'status']);
            $table->index(['student_id', 'company_id']);
            $table->index(['rfid_tag', 'status']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('rfid_registrations');
    }
};
