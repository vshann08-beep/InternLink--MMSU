<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use App\Models\RfidRegistration;
use App\Models\User;
use App\Models\Company;
use App\Models\CompanyIntern;
use Illuminate\Support\Facades\Storage;

/**
 * RFID REGISTRATION SEEDER
 * ==============================================
 * This seeder manages RFID tags ONLY for students created via SignUpCredentialsSeeder.
 * 
 * Features:
 * - Seeds RFID registrations only for signup credentials students
 * - Links RFIDs to companies when students are accepted
 * - Exports registered RFIDs to a file for reference
 * 
 * NOTE: This seeder now only works with students from SignUpCredentialsSeeder
 * ==============================================
 */
class RfidRegistrationSeeder extends Seeder
{
    /**
     * Run the database seeds.
     * Seeds RFID registrations only for SignUpCredentialsSeeder students.
     */
    public function run(): void
    {
        $this->command->info('==============================================');
        $this->command->info('RFID REGISTRATION SEEDER');
        $this->command->info('(SignUpCredentials Students ONLY)');
        $this->command->info('==============================================');

        // Step 1: Get SignUpCredentials students and sync their RFIDs
        $this->syncSignUpCredentialsStudents();

        // Step 2: Sync RFIDs with company interns
        $this->syncWithCompanyInterns();

        // Step 3: Generate report
        $this->generateReport();

        $this->command->info('');
        $this->command->info('==============================================');
        $this->command->info('RFID REGISTRATION SEEDING COMPLETE');
        $this->command->info('==============================================');
    }

    /**
     * Get student IDs from SignUpCredentialsSeeder storage
     */
    private function getSignUpCredentialStudentIds(): array
    {
        $storagePath = storage_path('app/signup_credentials.json');
        
        if (!file_exists($storagePath)) {
            $this->command->warn('No signup_credentials.json found. Using sample data.');
            // Return sample student ID from SignUpCredentialsSeeder default data
            return ['22-039999'];
        }
        
        $credentials = json_decode(file_get_contents($storagePath), true) ?? [];
        
        if (empty($credentials)) {
            $this->command->warn('No credentials in signup_credentials.json. Using sample data.');
            return ['22-039999'];
        }
        
        return array_column($credentials, 'student_id');
    }

    /**
     * Sync RFID data ONLY for SignUpCredentials students
     */
    private function syncSignUpCredentialsStudents(): void
    {
        $this->command->info('');
        $this->command->info('Step 1: Syncing RFIDs for SignUpCredentials students...');

        // Get student IDs from SignUpCredentialsSeeder
        $signupStudentIds = $this->getSignUpCredentialStudentIds();
        
        $this->command->info('Found ' . count($signupStudentIds) . ' SignUpCredentials students: ' . implode(', ', $signupStudentIds));

        // Only get users with RFID that are in the SignUpCredentials list
        $usersWithRfid = User::whereNotNull('rfid_tag')
            ->where('rfid_tag', '!=', '')
            ->whereIn('student_id', $signupStudentIds)
            ->get();

        $syncedCount = 0;

        foreach ($usersWithRfid as $user) {
            // Check if already registered
            $existing = RfidRegistration::where('rfid_tag', $user->rfid_tag)->first();
            
            if ($existing) {
                $this->command->warn("  RFID {$user->rfid_tag} already registered, skipping...");
                continue;
            }

            // Check if student already has a registration with different RFID
            $studentRegistration = RfidRegistration::where('student_id', $user->student_id)
                ->where('status', '!=', 'inactive')
                ->first();

            if ($studentRegistration) {
                $this->command->warn("  Student {$user->student_id} already has RFID: {$studentRegistration->rfid_tag}");
                continue;
            }

            // Create registration ONLY for SignUpCredentials students
            RfidRegistration::create([
                'user_id' => $user->id,
                'student_id' => $user->student_id,
                'student_name' => $user->name,
                'rfid_tag' => $user->rfid_tag,
                'rfid_registered_at' => now(),
                'status' => 'registered',
                'registered_by' => null,
            ]);

            $syncedCount++;
            $this->command->info("  [SignUpStudent] Synced: {$user->student_id} - {$user->name} (RFID: {$user->rfid_tag})");
        }

        $this->command->info("Synced {$syncedCount} RFIDs for SignUpCredentials students.");
        
        // Show warning for any SignUp students without RFID
        $usersWithoutRfid = User::whereNull('rfid_tag')
            ->whereIn('student_id', $signupStudentIds)
            ->get();
            
        if ($usersWithoutRfid->count() > 0) {
            $this->command->warn('');
            $this->command->warn('WARNING: The following SignUpCredentials students have no RFID assigned:');
            foreach ($usersWithoutRfid as $user) {
                $this->command->warn("  - {$user->student_id}: {$user->name}");
            }
            $this->command->warn('Please register RFID for these students via the RFID Registration Portal.');
        }
    }

    /**
     * Sync RFIDs with company interns
     * Links student RFIDs to their respective companies when accepted
     */
    private function syncWithCompanyInterns(): void
    {
        $this->command->info('');
        $this->command->info('Step 3: Syncing RFIDs with company interns...');

        $companyInterns = CompanyIntern::with(['user', 'company'])
            ->where('status', 'active')
            ->get();

        $syncedCount = 0;

        foreach ($companyInterns as $intern) {
            // Find RFID registration for this student
            $rfidRegistration = RfidRegistration::where('student_id', $intern->student_id)
                ->where('status', 'registered')
                ->first();

            if (!$rfidRegistration) {
                continue;
            }

            // Check if already synced
            if ($rfidRegistration->company_id == $intern->company_id) {
                continue;
            }

            // Link RFID to company
            try {
                $rfidRegistration->linkToCompany(
                    $intern->company_id,
                    $intern->company?->name,
                    $intern->application_id
                );

                $syncedCount++;
                $this->command->info("  Synced: {$intern->student_name} -> {$intern->company?->name}");
            } catch (\Exception $e) {
                $this->command->error("  Error syncing {$intern->student_name}: {$e->getMessage()}");
            }
        }

        $this->command->info("Synced {$syncedCount} RFIDs with company interns.");
    }

    /**
     * Generate and save report of all registered RFIDs
     */
    private function generateReport(): void
    {
        $this->command->info('');
        $this->command->info('Step 4: Generating RFID registration report...');

        $registrations = RfidRegistration::with(['user', 'company'])
            ->orderBy('status')
            ->orderBy('student_name')
            ->get();

        // Build output
        $output = [];
        $output[] = '==============================================';
        $output[] = 'RFID REGISTRATION REPORT';
        $output[] = 'Generated: ' . now()->format('Y-m-d H:i:s');
        $output[] = '==============================================';
        $output[] = '';

        // Group by status
        $grouped = $registrations->groupBy('status');

        // Registered only
        if (isset($grouped['registered'])) {
            $output[] = 'REGISTERED (Not Linked to Company)';
            $output[] = str_repeat('-', 50);
            
            foreach ($grouped['registered'] as $reg) {
                $line = sprintf(
                    "  RFID: %-12s | Name: %-25s | ID: %s",
                    $reg->rfid_tag,
                    $reg->student_name,
                    $reg->student_id
                );
                $output[] = $line;
                $this->command->info($line);
            }
            $output[] = '';
        }

        // Linked to company
        if (isset($grouped['linked_to_company'])) {
            $output[] = 'LINKED TO COMPANIES';
            $output[] = str_repeat('-', 50);
            
            foreach ($grouped['linked_to_company'] as $reg) {
                $line = sprintf(
                    "  RFID: %-12s | Name: %-25s | ID: %-12s | Company: %s",
                    $reg->rfid_tag,
                    $reg->student_name,
                    $reg->student_id,
                    $reg->company_name ?? 'N/A'
                );
                $output[] = $line;
                $this->command->info($line);
            }
            $output[] = '';
        }

        // Summary
        $output[] = '==============================================';
        $output[] = 'SUMMARY';
        $output[] = '==============================================';
        $output[] = "Total RFID Registrations: {$registrations->count()}";
        $output[] = "  - Registered (only): " . ($grouped['registered'] ?? collect())->count();
        $output[] = "  - Linked to Company: " . ($grouped['linked_to_company'] ?? collect())->count();
        $output[] = "  - Inactive: " . ($grouped['inactive'] ?? collect())->count();
        $output[] = '==============================================';

        // Display summary
        $this->command->info('');
        $this->command->info('==============================================');
        $this->command->info('SUMMARY');
        $this->command->info('==============================================');
        $this->command->info("Total RFID Registrations: {$registrations->count()}");
        $this->command->info("  - Registered (only): " . ($grouped['registered'] ?? collect())->count());
        $this->command->info("  - Linked to Company: " . ($grouped['linked_to_company'] ?? collect())->count());
        $this->command->info("  - Inactive: " . ($grouped['inactive'] ?? collect())->count());
        $this->command->info('==============================================');

        // Save to file
        $filePath = 'rfid/rfid_registrations_report.txt';
        Storage::put($filePath, implode("\n", $output));

        $fullPath = storage_path('app/' . $filePath);
        $this->command->info("");
        $this->command->info("Report saved to: {$fullPath}");
    }

    /**
     * Add a new RFID registration programmatically.
     * This method can be called from other seeders or controllers.
     *
     * @param array $rfidData
     * @return RfidRegistration|null
     */
    public static function addRegistration(array $rfidData): ?RfidRegistration
    {
        // Check if RFID already exists
        $existing = RfidRegistration::where('rfid_tag', $rfidData['rfid'])->first();
        if ($existing) {
            return null;
        }

        // Find or create user
        $user = User::where('student_id', $rfidData['student_id'])->first();
        
        if (!$user) {
            return null;
        }

        // Check if student already has active registration
        $studentReg = RfidRegistration::where('student_id', $rfidData['student_id'])
            ->where('status', '!=', 'inactive')
            ->first();

        if ($studentReg) {
            return null;
        }

        return RfidRegistration::create([
            'user_id' => $user->id,
            'student_id' => $rfidData['student_id'],
            'student_name' => $rfidData['name'] ?? $user->name,
            'rfid_tag' => $rfidData['rfid'],
            'rfid_registered_at' => now(),
            'company_id' => $rfidData['company_id'] ?? null,
            'company_name' => isset($rfidData['company_id']) ? Company::find($rfidData['company_id'])?->name : null,
            'status' => isset($rfidData['company_id']) ? 'linked_to_company' : 'registered',
            'registered_by' => $rfidData['registered_by'] ?? null,
        ]);
    }

    /**
     * Get all registered RFIDs as array.
     *
     * @return array
     */
    public static function getAllRegisteredRfids(): array
    {
        return RfidRegistration::with(['user', 'company'])
            ->where('status', '!=', 'inactive')
            ->get()
            ->map(function ($reg) {
                return [
                    'rfid' => $reg->rfid_tag,
                    'name' => $reg->student_name,
                    'student_id' => $reg->student_id,
                    'status' => $reg->status,
                    'company_id' => $reg->company_id,
                    'company_name' => $reg->company_name,
                ];
            })
            ->toArray();
    }

    /**
     * Export registered RFIDs to JSON file.
     *
     * @return string Path to exported file
     */
    public static function exportToJson(): string
    {
        $registrations = self::getAllRegisteredRfids();
        
        $data = [
            'exported_at' => now()->toDateTimeString(),
            'total_count' => count($registrations),
            'registrations' => $registrations,
        ];

        $filePath = 'rfid/registered_rfids.json';
        Storage::put($filePath, json_encode($data, JSON_PRETTY_PRINT));

        return storage_path('app/' . $filePath);
    }
}
