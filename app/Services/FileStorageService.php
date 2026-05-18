<?php

namespace App\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\File;

class FileStorageService
{
    private $storagePath;
    
    public function __construct()
    {
        $this->storagePath = storage_path('app/data');
        $this->ensureStorageDirectory();
    }
    
    private function ensureStorageDirectory()
    {
        if (!File::exists($this->storagePath)) {
            File::makeDirectory($this->storagePath, 0755, true);
        }
    }
    
    public function getAnnouncements(): Collection
    {
        $file = $this->storagePath . '/announcements.json';
        
        if (!File::exists($file)) {
            return $this->getDefaultAnnouncements();
        }
        
        $data = json_decode(File::get($file), true);
        return collect($data)->map(function ($item) {
            $item['formatted_date'] = \Carbon\Carbon::parse($item['created_at'])->format('F d, Y');
            $item['formatted_time'] = \Carbon\Carbon::parse($item['created_at'])->format('g:i A');
            return (object)$item;
        });
    }
    
    public function createAnnouncement(array $data): void
    {
        $announcements = $this->getAnnouncements()->map(function($item) {
            return (array)$item;
        })->toArray();
        
        $newAnnouncement = [
            'id' => $this->getNextId($announcements),
            'title' => $data['title'],
            'content' => $data['content'],
            'author_type' => $data['author_type'] ?? 'coordinator',
            'author_id' => 1,
            'author_name' => $data['author_name'] ?? 'Coordinator',
            'expires_at' => $data['expires_at'] ?? null,
            'is_active' => true,
            'created_at' => now()->toISOString(),
            'updated_at' => now()->toISOString()
        ];
        
        $announcements[] = $newAnnouncement;
        
        File::put($this->storagePath . '/announcements.json', json_encode($announcements, JSON_PRETTY_PRINT));
    }

    public function updateAnnouncement(int $id, array $data): bool
    {
        $file = $this->storagePath . '/announcements.json';

        if (!File::exists($file)) {
            return false;
        }

        $announcements = json_decode(File::get($file), true) ?? [];
        $updated = false;

        foreach ($announcements as &$announcement) {
            if (($announcement['id'] ?? null) === $id) {
                $announcement['title'] = $data['title'] ?? ($announcement['title'] ?? '');
                $announcement['content'] = $data['content'] ?? ($announcement['content'] ?? '');
                $announcement['updated_at'] = now()->toISOString();
                $updated = true;
                break;
            }
        }

        if (!$updated) {
            return false;
        }

        File::put($file, json_encode($announcements, JSON_PRETTY_PRINT));
        return true;
    }

    public function deleteAnnouncement(int $id): bool
    {
        $file = $this->storagePath . '/announcements.json';

        if (!File::exists($file)) {
            return false;
        }

        $announcements = json_decode(File::get($file), true) ?? [];
        $found = false;

        foreach ($announcements as $key => $announcement) {
            if (($announcement['id'] ?? null) === $id) {
                unset($announcements[$key]);
                $found = true;
                break;
            }
        }

        if (!$found) {
            return false;
        }

        // Re-index array
        $announcements = array_values($announcements);

        File::put($file, json_encode($announcements, JSON_PRETTY_PRINT));
        return true;
    }

    public function getApplications(): Collection
    {
        $file = $this->storagePath . '/applications.json';
        
        if (!File::exists($file)) {
            return $this->getDefaultApplications();
        }
        
        $data = json_decode(File::get($file), true);
        return collect($data)->map(function ($item) {
            $item['formatted_date'] = \Carbon\Carbon::parse($item['created_at'])->format('F d, Y');
            $item['formatted_time'] = \Carbon\Carbon::parse($item['created_at'])->format('g:i A');
            return (object)$item;
        });
    }
    
    public function createApplication(array $data): void
    {
        $file = $this->storagePath . '/applications.json';
        
        // Ensure directory exists with proper permissions
        if (!File::exists($this->storagePath)) {
            File::makeDirectory($this->storagePath, 0755, true);
        }
        
        // Read existing applications
        $applications = [];
        if (File::exists($file)) {
            $content = File::get($file);
            $applications = json_decode($content, true) ?? [];
        }
        
        $newApplication = [
            'id' => $this->getNextId($applications),
            'student_name' => $data['student_name'],
            'student_id' => $data['student_id'],
            'student_email' => $data['student_email'],
            'company_name' => $data['company_name'],
            'position' => $data['position'],
            'notes' => $data['notes'] ?? null,
            'status' => 'pending',
            'created_at' => now()->toISOString(),
            'updated_at' => now()->toISOString()
        ];
        
        $applications[] = $newApplication;
        
        $result = File::put($file, json_encode($applications, JSON_PRETTY_PRINT));
        
        if (!$result) {
            throw new \Exception('Failed to write applications.json');
        }
    }
    
    public function updateApplicationStatus(int $id, string $status, string $notes = null): void
    {
        $applications = $this->getApplications()->map(function($item) {
            return (array)$item;
        })->toArray();
        
        foreach ($applications as &$application) {
            if ($application['id'] === $id) {
                $application['status'] = $status;
                if ($notes) {
                    $application['notes'] = ($application['notes'] ?? '') . "\n\n" . $notes;
                }
                $application['updated_at'] = now()->toISOString();
                break;
            }
        }
        
        File::put($this->storagePath . '/applications.json', json_encode($applications, JSON_PRETTY_PRINT));
    }
    
    public function getApplicationsByStudent(string $studentId): Collection
    {
        return $this->getApplications()->filter(function ($app) use ($studentId) {
            return $app->student_id === $studentId;
        });
    }
    
    public function getApplicationsByStatus(string $status): Collection
    {
        return $this->getApplications()->filter(function ($app) use ($status) {
            return $app->status === $status;
        });
    }
    
    private function getNextId(array $array): int
    {
        if (empty($array)) {
            return 1;
        }
        $ids = array_map(function($item) {
            return is_array($item) ? $item['id'] : $item->id;
        }, $array);
        return max($ids) + 1;
    }
    
    private function getDefaultAnnouncements(): Collection
    {
        return collect([
            (object)[
                'id' => 1,
                'title' => 'Welcome to InternLink',
                'content' => 'This is a sample announcement for testing purposes. All students can view announcements posted by coordinators.',
                'author_type' => 'coordinator',
                'author_id' => 1,
                'author_name' => 'Coordinator',
                'expires_at' => null,
                'is_active' => true,
                'created_at' => now()->toISOString(),
                'formatted_date' => now()->format('F d, Y'),
                'formatted_time' => now()->format('g:i A')
            ],
            (object)[
                'id' => 2,
                'title' => 'Internship Application Deadline',
                'content' => 'Please submit your HTI internship applications before end of this month. Make sure to include all required information.',
                'author_type' => 'coordinator',
                'author_id' => 1,
                'author_name' => 'Coordinator',
                'expires_at' => null,
                'is_active' => true,
                'created_at' => now()->subDays(2)->toISOString(),
                'formatted_date' => now()->subDays(2)->format('F d, Y'),
                'formatted_time' => now()->subDays(2)->format('g:i A')
            ]
        ]);
    }
    
    private function getDefaultApplications(): Collection
    {
        return collect([
            (object)[
                'id' => 1,
                'student_name' => 'John Doe',
                'student_id' => 'TEMP-2023-001',
                'student_email' => 'temp.student@internlink.com',
                'company_name' => 'Tech Company Inc',
                'position' => 'Web Developer Intern',
                'notes' => 'Interested in frontend development',
                'status' => 'pending',
                'created_at' => now()->toISOString(),
                'formatted_date' => now()->format('F d, Y'),
                'formatted_time' => now()->format('g:i A')
            ]
        ]);
    }
    
    /**
     * Save student profile to file storage
     */
    public function saveStudentProfile(string $studentId, array $data): void
    {
        $file = $this->storagePath . '/profiles.json';
        
        $profiles = [];
        if (File::exists($file)) {
            $profiles = json_decode(File::get($file), true) ?? [];
        }
        
        // Update or add profile
        $profiles[$studentId] = $data;
        
        File::put($file, json_encode($profiles, JSON_PRETTY_PRINT));
    }
    
    /**
     * Get student profile from file storage
     */
    public function getStudentProfile(string $studentId): ?array
    {
        $file = $this->storagePath . '/profiles.json';
        
        if (!File::exists($file)) {
            return null;
        }
        
        $profiles = json_decode(File::get($file), true) ?? [];
        
        return $profiles[$studentId] ?? null;
    }
}
