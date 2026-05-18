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
        // For SQLite, we need to recreate the table with the correct enum
        // since SQLite doesn't support ALTER COLUMN
        
        // Get all existing notifications
        $notifications = DB::table('notifications')->get();
        
        // Drop the old table
        Schema::dropIfExists('notifications');
        
        // Create new table with correct enum
        Schema::create('notifications', function (Blueprint $table) {
            $table->id();
            $table->string('student_id');
            $table->string('title');
            $table->text('message');
            // Updated enum with all notification types including company_recommendation
            $table->enum('type', [
                'application_accepted', 
                'application_rejected', 
                'general', 
                'company_recommendation', 
                'recommendation_accepted', 
                'recommendation_rejected',
                'company_selection',
                'company_selection_approved',
                'company_selection_rejected',
                'announcement',
                'internship_removed'
            ])->default('general');
            $table->boolean('is_read')->default(false);
            $table->morphs('notifiable');
            $table->timestamps();
            
            $table->index('student_id');
            $table->index('is_read');
            $table->index('type');
        });
        
        // Re-insert all notifications with general type if they had an invalid type
        foreach ($notifications as $notification) {
            DB::table('notifications')->insert([
                'id' => $notification->id,
                'student_id' => $notification->student_id,
                'title' => $notification->title,
                'message' => $notification->message,
                'type' => in_array($notification->type, [
                    'application_accepted', 
                    'application_rejected', 
                    'general', 
                    'company_recommendation', 
                    'recommendation_accepted', 
                    'recommendation_rejected',
                    'company_selection',
                    'company_selection_approved',
                    'company_selection_rejected',
                    'announcement',
                    'internship_removed'
                ]) ? $notification->type : 'general',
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
