<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use App\Models\FormFolder;
use App\Models\User;

class FormFolderSeeder extends Seeder
{
    /**
     * Run the database seeds.
     *
     * @return void
     */
    public function run()
    {
        // Get first coordinator or create one
        $coordinator = User::where('role', 'coordinator')->first();
        
        if (!$coordinator) {
            $this->command->info('No coordinator found. Skipping form folder seeding.');
            return;
        }

        $defaultFolders = [
            [
                'name' => 'DTR Templates',
                'description' => 'Daily Time Record forms and templates for students'
            ],
            [
                'name' => 'Journal Forms',
                'description' => 'Weekly journal and report templates'
            ],
            [
                'name' => 'Evaluation Forms',
                'description' => 'Performance evaluation and assessment forms'
            ],
            [
                'name' => 'Certificate Forms',
                'description' => 'Certificate request and completion forms'
            ],
            [
                'name' => 'MOA Templates',
                'description' => 'Memorandum of Agreement templates for company partnerships'
            ],
            [
                'name' => 'Endorsement Letters',
                'description' => 'Company endorsement and recommendation letters'
            ]
        ];

        foreach ($defaultFolders as $folderData) {
            FormFolder::firstOrCreate(
                [
                    'name' => $folderData['name'],
                    'coordinator_id' => $coordinator->id
                ],
                [
                    'description' => $folderData['description'],
                    'department' => $coordinator->department,
                    'is_active' => true
                ]
            );
        }

        $this->command->info('Default form folders created successfully!');
    }
}
