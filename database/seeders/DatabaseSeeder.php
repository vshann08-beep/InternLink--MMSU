<?php

namespace Database\Seeders;

// use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database.
     *
     * @return void
     */
    public function run()
    {
        $this->call([
            AdminSeeder::class,
            UserAccountSeeder::class,
            OjtInternSeeder::class,
            CompanySeeder::class,
            CompanyApplicationSeeder::class,
            CompanyInternSeeder::class,
            VerificationCredentialsSeeder::class,
            FormFolderSeeder::class,
            DepartmentsAndSectionsSeeder::class, // Create departments and sections with passkeys
            CCISFourthYearStudentsSeeder::class,
            TestPerformanceRatingNotificationsSeeder::class,
            StudentRfidSeeder::class, // Assign RFID tags to all registered students
            SignUpCredentialsSeeder::class, // Create users from student signup credentials
            RfidRegistrationSeeder::class, // Seed RFID registrations and sync with company interns
            CoordinatorSignUpCreds::class, // Create coordinators from signup credentials
        ]);
    }
}
