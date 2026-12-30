<?php

namespace Database\Factories;

use App\Models\Contact;
use App\Models\ContactNote;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ContactNote>
 */
class ContactNoteFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'contact_id' => Contact::factory(),
            'household_id' => fn (array $attributes) => Contact::findOrFail($attributes['contact_id'])->household_id,
            'created_by' => User::factory(),
            'visibility' => 'private',
            'kind' => ContactNote::NOTE,
            'body' => fake()->sentence(),
            'happened_at' => now(),
        ];
    }
}
