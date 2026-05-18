<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use App\Models\User;
use Illuminate\Support\Facades\Storage;

/**
 * REGISTERED RFID ASSIGNMENTS
 * ==============================================
 * STUDENTS:
 *   RFID: 2817547462   | Name: Carrielyn Kate Rosaro     | ID: 22-020764
 *   RFID: 3360853653   | Name: Maria Santos              | ID: 22-030001
 *
 * OJTS:3360853653
 *   RFID: 3348023269   | Name: Reymond Sebastian         | ID: OJT-2026-003
 *
 * ==============================================
 * Total registered RFID assignments: 3
 * ==============================================
 */
class StudentRfidSeeder extends Seeder
{
    /**
     * Registered RFID numbers with student details.
     * Update this array when new RFIDs are registered in the database.
     */
    private array $registeredRfids = [
        [
            'rfid' => '2817547462',
            'name' => 'Carrielyn Kate Rosaro',
            'student_id' => '22-020764',
            'type' => 'student',
        ],
        [
            'rfid' => '3360853653',
            'name' => 'Maria Santos',
            'student_id' => '22-030001',
            'type' => 'student',
        ],
        [
            'rfid' => '3348023269',
            'name' => 'Reymond Sebastian',
            'student_id' => 'OJT-2026-003',
            'type' => 'ojt',
        ],
    ];

    /**
     * Run the database seeds.
     * Displays only registered RFID assignments and saves to file.
     */
    public function run(): void
    {
        $this->command->info('==============================================');
        $this->command->info('REGISTERED RFID ASSIGNMENTS');
        $this->command->info('==============================================');

        // Get all students with RFID tags (registered only)
        $registeredStudents = User::where(function ($query) {
            $query->where('role', 'student')
                ->orWhere('user_type', 'student')
                ->orWhere('user_type', 'ojt')
                ->orWhere('user_type', 'intern');
        })
            ->whereNotNull('rfid_tag')
            ->where('rfid_tag', '!=', '')
            ->orderBy('name')
            ->get();

        if ($registeredStudents->isEmpty()) {
            $this->command->warn('No registered RFID assignments found in database.');
            return;
        }

        // Build output for console and file
        $output = [];
        $output[] = '==============================================';
        $output[] = 'REGISTERED RFID ASSIGNMENTS';
        $output[] = 'Generated: ' . now()->format('Y-m-d H:i:s');
        $output[] = '==============================================';

        // Group by user type
        $grouped = $registeredStudents->groupBy('user_type');

        foreach ($grouped as $type => $students) {
            $output[] = '';
            $output[] = strtoupper($type ?: 'STUDENT') . 'S:';
            $output[] = '';

            $this->command->info('');
            $this->command->info(strtoupper($type ?: 'STUDENT') . 'S:');
            $this->command->info('');

            foreach ($students as $student) {
                $line = sprintf(
                    "  RFID: %-12s | Name: %-25s | ID: %s",
                    $student->rfid_tag,
                    $student->name,
                    $student->student_id ?? 'N/A'
                );
                $output[] = $line;
                $this->command->info($line);
            }
        }

        $output[] = '';
        $output[] = "==============================================";
        $output[] = "Total registered RFID assignments: {$registeredStudents->count()}";
        $output[] = "==============================================";

        $this->command->info('');
        $this->command->info("==============================================");
        $this->command->info("Total registered RFID assignments: {$registeredStudents->count()}");
        $this->command->info("==============================================");

        // Save to file
        $filePath = 'rfid/registered_rfids.txt';
        Storage::put($filePath, implode("\n", $output));

        $fullPath = storage_path('app/' . $filePath);
        $this->command->info('');
        $this->command->info("Saved to: {$fullPath}");
    }
}
