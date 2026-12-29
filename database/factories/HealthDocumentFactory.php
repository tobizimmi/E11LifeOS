<?php

namespace Database\Factories;

use App\Models\HealthDocument;
use App\Models\HealthProfile;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<HealthDocument>
 */
class HealthDocumentFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'health_profile_id' => HealthProfile::factory(),
            'user_id' => fn (array $attributes) => HealthProfile::findOrFail($attributes['health_profile_id'])->user_id,
            'kind' => 'finding',
            'title' => 'Befund Orthopädie',
            'doctor' => 'Dr. Braun',
            'document_on' => '2026-05-04',
            'path' => HealthDocument::FOLDER.'/1/'.fake()->uuid().'.pdf',
            'original_name' => 'befund.pdf',
            'mime_type' => 'application/pdf',
            'size' => 1200,
        ];
    }
}
