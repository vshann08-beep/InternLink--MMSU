<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Models\PerformanceEvaluation;

class FixPerformanceEvaluationLevels extends Command
{
    protected $signature = 'evaluations:fix-levels {--dry-run : Show what would be updated without making changes}';
    protected $description = 'Recalculate performance levels for all performance evaluations';

    public function handle(): int
    {
        $dryRun = $this->option('dry-run');
        
        if ($dryRun) {
            $this->info('DRY RUN MODE - No changes will be made');
            $this->newLine();
        }

        $evaluations = PerformanceEvaluation::whereIn('status', ['submitted', 'reviewed', 'approved'])->get();
        
        $total = $evaluations->count();
        $updated = 0;
        $errors = 0;

        $this->info("Found {$total} evaluations to process...");
        $this->newLine();

        $bar = $this->output->createProgressBar($total);
        $bar->start();

        foreach ($evaluations as $evaluation) {
            try {
                $oldRating = $evaluation->overall_rating;
                $oldPercentage = $evaluation->overall_percentage;
                $oldLevel = $evaluation->getPerformanceLevelAttribute();

                // Recalculate
                $newRating = $evaluation->calculateOverallRating();
                $newPercentage = $newRating; // Since rating is now percentage
                
                // Temporarily set for getPerformanceLevelAttribute to work
                $evaluation->overall_percentage = $newPercentage;
                $newLevel = $evaluation->getPerformanceLevelAttribute();

                if ($dryRun) {
                    if ($oldLevel !== $newLevel) {
                        $this->newLine();
                        $this->info("ID: {$evaluation->id} - {$evaluation->trainee_name}");
                        $this->line("  Old: {$oldRating} rating / {$oldPercentage}% = {$oldLevel}");
                        $this->line("  New: {$newRating} rating / {$newPercentage}% = {$newLevel}");
                    }
                } else {
                    $evaluation->overall_rating = $newRating;
                    $evaluation->overall_percentage = $newPercentage;
                    $evaluation->save();
                }
                
                $updated++;
            } catch (\Exception $e) {
                $this->newLine();
                $this->error("Error updating evaluation {$evaluation->id}: {$e->getMessage()}");
                $errors++;
            }
            
            $bar->advance();
        }

        $bar->finish();
        $this->newLine(2);

        if ($dryRun) {
            $this->info("Dry run complete. {$updated} evaluations would be updated.");
            $this->line("Run without --dry-run to apply changes.");
        } else {
            $this->info("Update complete! {$updated} evaluations updated successfully.");
            if ($errors > 0) {
                $this->warn("{$errors} errors occurred.");
            }
        }

        return 0;
    }
}
