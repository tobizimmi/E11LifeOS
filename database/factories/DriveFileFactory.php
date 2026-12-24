<?php

namespace Database\Factories;

use App\Models\DriveFile;
use App\Models\NetworkDrive;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DriveFile>
 */
class DriveFileFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $name = $this->faker->unique()->word().'.pdf';

        return [
            'network_drive_id' => NetworkDrive::factory(),
            'name' => $name,
            'path' => $name,
            'path_hash' => fn (array $attributes) => sha1($attributes['path']),
            'is_dir' => false,
            'size' => 1024,
            'seen_at' => now(),
        ];
    }
}
