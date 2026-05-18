<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use App\Models\CompanyRecommendation;
use App\Models\Notification;
use App\Models\User;
use App\Models\Company;

class FixMissingNotifications extends Command
{
    protected $signature = 'fix:missing-notifications';
    protected $description = 'Fix missing notifications for existing recommendations';

    public function handle()
    {
        $recommendations = CompanyRecommendation::whereNotExists(function ($query) {
            $query->select(DB::raw(1))
                  ->from('notifications')
                  ->whereColumn('notifications.notifiable_id', 'company_recommendations.id')
                  ->where('notifications.notifiable_type', CompanyRecommendation::class);
        })->get();

        $this->info("Found {$recommendations->count()} recommendations without notifications");

        foreach ($recommendations as $rec) {
            try {
                $coordinator = User::find($rec->coordinator_id);
                $company = Company::find($rec->company_id);

                Notification::create([
                    'student_id' => $rec->student_id,
                    'title' => 'New Company Recommendation',
                    'message' => "{$coordinator?->name} has recommended {$company?->name}" . ($rec->position ? " for a {$rec->position} position" : "") . ". Click to view details.",
                    'type' => 'company_recommendation',
                    'notifiable_type' => CompanyRecommendation::class,
                    'notifiable_id' => $rec->id,
                ]);

                $this->info("Created notification for recommendation {$rec->id}");
            } catch (\Exception $e) {
                $this->error("Failed for recommendation {$rec->id}: " . $e->getMessage());
            }
        }

        return 0;
    }
}
