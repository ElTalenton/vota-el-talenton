<?php

namespace Database\Seeders;

use App\Models\VotingWindow;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        $this->call(ProjectSeeder::class);

        VotingWindow::query()->firstOrCreate(
            ['event_key' => (string) config('voting.window.event_key')],
            [
                'opens_at' => null,
                'closes_at' => null,
                'timezone' => (string) config('voting.window.timezone'),
            ],
        );
    }
}
