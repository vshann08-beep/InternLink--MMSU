<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Models\StudentProgress;
use App\Models\User;

class RecalculateStudentProgress extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'progress:recalculate {--student= : Specific student ID to recalculate}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Recalculate student progress from attendance records with accurate fractional hours';

    /**
     * Execute the console command.
     */
    public function handle()
    {
        $studentId = $this->option('student');
        
        if ($studentId) {
            // Recalculate for specific student
            $progress = StudentProgress::where('student_id', $studentId)->first();
            if ($progress) {
                $result = $progress->updateFromAttendance();
                $this->info("Recalculated progress for student {$studentId}:");
                $this->info("  Hours: {$result['total_hours']}");
                $this->info("  Days: {$result['days_present']}");
                $this->info("  Progress: {$result['completion_percentage']}%");
            } else {
                $this->warn("No progress record found for student {$studentId}");
            }
        } else {
            // Recalculate for all students
            $progressRecords = StudentProgress::all();
            $count = $progressRecords->count();
            
            $this->info("Recalculating progress for {$count} students...");
            
            $bar = $this->output->createProgressBar($count);
            $bar->start();
            
            foreach ($progressRecords as $progress) {
                $progress->updateFromAttendance();
                $bar->advance();
            }
            
            $bar->finish();
            $this->newLine();
            $this->info("Progress recalculation complete!");
        }
        
        return Command::SUCCESS;
    }
}
