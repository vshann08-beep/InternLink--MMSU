<?php

namespace Database\Seeders;

use App\Models\Department;
use App\Models\Section;
use Illuminate\Database\Seeder;

class DepartmentsAndSectionsSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        // Create Information Technology Department
        $itDepartment = Department::create([
            'name' => 'Information Technology',
            'code' => 'IT',
            'description' => 'Department of Information Technology',
            'is_active' => true,
        ]);

        // Create Computer Science Department
        $csDepartment = Department::create([
            'name' => 'Computer Science',
            'code' => 'CS',
            'description' => 'Department of Computer Science',
            'is_active' => true,
        ]);

        // Create Sections for IT
        Section::create([
            'department_id' => $itDepartment->id,
            'name' => 'Section A',
            'code' => 'A',
            'passkey' => Section::generatePasskey(),
            'max_students' => 50,
            'enrolled_count' => 0,
            'is_active' => true,
        ]);

        Section::create([
            'department_id' => $itDepartment->id,
            'name' => 'Section B',
            'code' => 'B',
            'passkey' => Section::generatePasskey(),
            'max_students' => 50,
            'enrolled_count' => 0,
            'is_active' => true,
        ]);

        // Create Sections for CS
        Section::create([
            'department_id' => $csDepartment->id,
            'name' => 'Section A',
            'code' => 'A',
            'passkey' => Section::generatePasskey(),
            'max_students' => 50,
            'enrolled_count' => 0,
            'is_active' => true,
        ]);

        Section::create([
            'department_id' => $csDepartment->id,
            'name' => 'Section B',
            'code' => 'B',
            'passkey' => Section::generatePasskey(),
            'max_students' => 50,
            'enrolled_count' => 0,
            'is_active' => true,
        ]);

        $this->command->info('Departments and Sections seeded successfully!');
        $this->command->info('');
        $this->command->info('Generated Passkeys:');
        
        foreach (Section::with('department')->get() as $section) {
            $this->command->info("  {$section->department->name} - {$section->name}: {$section->passkey}");
        }
    }
}
