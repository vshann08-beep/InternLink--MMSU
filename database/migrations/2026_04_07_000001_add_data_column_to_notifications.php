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
        // For SQLite, we need to handle column addition carefully
        // Since SQLite has limited ALTER TABLE support, we may need to recreate the table
        
        if (DB::getDriverName() === 'sqlite') {
            // SQLite: Recreate table with new column
            $notifications = DB::table('notifications')->get()->toArray();
            
            Schema::dropIfExists('notifications');
            
            Schema::create('notifications', function (Blueprint $table) {
                $table->id();
                $table->string('student_id');
                $table->string('title');
                $table->text('message');
                $table->string('type')->default('general');
                $table->boolean('is_read')->default(false);
                $table->string('notifiable_type')->nullable();
                $table->unsignedBigInteger('notifiable_id')->nullable();
                $table->json('data')->nullable(); // New column for storing additional notification data
                $table->timestamps();
                
                $table->index('student_id');
                $table->index('is_read');
                $table->index('type');
                $table->index(['notifiable_type', 'notifiable_id']);
            });
            
            // Restore data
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
                    'data' => $notification->data ?? null,
                    'created_at' => $notification->created_at ?? now(),
                    'updated_at' => $notification->updated_at ?? now(),
                ]);
            }
        } else {
            // MySQL/PostgreSQL: Simple column addition
            Schema::table('notifications', function (Blueprint $table) {
                $table->json('data')->nullable()->after('notifiable_id');
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            // SQLite: Recreate table without the column
            $notifications = DB::table('notifications')->get()->toArray();
            
            Schema::dropIfExists('notifications');
            
            Schema::create('notifications', function (Blueprint $table) {
                $table->id();
                $table->string('student_id');
                $table->string('title');
                $table->text('message');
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
            
            // Restore data (without data column)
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
        } else {
            // MySQL/PostgreSQL: Simple column removal
            Schema::table('notifications', function (Blueprint $table) {
                $table->dropColumn('data');
            });
        }
    }
};
