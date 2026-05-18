<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // For SQLite, we need to recreate the table completely
        // Step 1: Get all existing data
        $notifications = DB::table('notifications')->get()->toArray();
        
        // Step 2: Drop the table
        Schema::dropIfExists('notifications');
        
        // Step 3: Create new table without CHECK constraint using string instead of enum
        Schema::create('notifications', function (Blueprint $table) {
            $table->id();
            $table->string('student_id');
            $table->string('title');
            $table->text('message');
            // Use string instead of enum for SQLite compatibility
            $table->string('type')->default('general');
            $table->boolean('is_read')->default(false);
            $table->string('notifiable_type')->nullable();
            $table->unsignedBigInteger('notifiable_id')->nullable();
            $table->timestamps();
            
            $table->index('student_id');
            $table->index('is_read');
            $table->index('type');
            $table->index(['notifiable_type', 'notifiable_id']);
        });
        
        // Step 4: Re-insert all data
        foreach ($notifications as $notification) {
            DB::table('notifications')->insert([
                'id' => $notification->id,
                'student_id' => $notification->student_id,
                'title' => $notification->title,
                'message' => $notification->message,
                'type' => $notification->type ?? 'general',
                'is_read' => $notification->is_read ?? false,
                'notifiable_type' => $notification->notifiable_type ?? null,
                'notifiable_id' => $notification->notifiable_id ?? null,
                'created_at' => $notification->created_at ?? now(),
                'updated_at' => $notification->updated_at ?? now(),
            ]);
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('notifications');
    }
};
