<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class CheckCompanyAssignments extends Command
{
    protected $signature = 'attendance:check-companies';
    protected $description = 'Check company assignments for students and attendance records';

    public function handle()
    {
        $this->info('=== Company Information ===');
        $companies = DB::table('companies')->select('id', 'company_code', 'name')->get();
        foreach ($companies as $c) {
            $this->info("  {$c->id}: {$c->company_code} - {$c->name}");
        }

        $this->info('');
        $this->info('=== Active Company Interns ===');
        $interns = DB::table('company_interns')
            ->join('users', 'company_interns.user_id', '=', 'users.id')
            ->where('company_interns.status', 'active')
            ->select('company_interns.company_id', 'users.student_id', 'users.name')
            ->get();
        foreach ($interns as $i) {
            $this->info("  Company {$i->company_id}: {$i->name} ({$i->student_id})");
        }

        $this->info('');
        $this->info('=== Attendance Records by Company ===');
        $records = DB::table('attendance_records')
            ->selectRaw('company_id, COUNT(*) as count')
            ->groupBy('company_id')
            ->get();
        foreach ($records as $r) {
            $this->info("  Company {$r->company_id}: {$r->count} records");
        }

        $this->info('');
        $this->info('=== Recent Attendance Records ===');
        $recent = DB::table('attendance_records')
            ->orderBy('recorded_at', 'desc')
            ->take(5)
            ->get();
        foreach ($recent as $r) {
            $this->info("  {$r->recorded_at}: {$r->student_name} (Company {$r->company_id})");
        }

        return 0;
    }
}
