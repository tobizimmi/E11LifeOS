<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A member's income tax return of one year in preparation. `entries` only holds what the member
 * entered or changed; everything else is collected from the app each time (App\Support\Tax\TaxReturnData).
 *
 * @property int $id
 * @property int $user_id
 * @property int $household_id
 * @property int $year
 * @property ?array<string, mixed> $person
 * @property ?array<string, float|string> $entries
 * @property ?array<string, mixed> $assessment
 * @property ?Carbon $filed_on
 * @property-read User $user
 */
#[Fillable(['user_id', 'household_id', 'year', 'person', 'entries', 'filed_on', 'assessment'])]
#[Hidden(['person', 'entries', 'assessment'])]
class TaxReturn extends Model
{
    protected function casts(): array
    {
        return [
            'year' => 'integer',
            'person' => 'encrypted:array',
            'entries' => 'encrypted:array',
            'assessment' => 'encrypted:array',
            'filed_on' => 'date',
        ];
    }

    /**
     * The member's return of the year; a new one takes over the personal data of the latest earlier one.
     */
    public static function for(User $user, int $householdId, int $year): self
    {
        $existing = self::where('user_id', $user->id)->where('year', $year)->first();

        if ($existing) {
            return $existing;
        }

        $latest = self::where('user_id', $user->id)->orderByDesc('year')->first();

        return self::firstOrCreate(['user_id' => $user->id, 'year' => $year], ['household_id' => $householdId, 'person' => $latest?->person]);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function personal(string $key, mixed $default = ''): mixed
    {
        return ($this->person ?? [])[$key] ?? $default;
    }

    public function isJoint(): bool
    {
        return (bool) $this->personal('joint', false);
    }

    /**
     * @return list<array{first: string, name: string, birth: string, id: string}>
     */
    public function children(): array
    {
        return array_values(array_map(
            fn (array $child) => ['first' => (string) ($child['first'] ?? ''), 'name' => (string) ($child['name'] ?? ''), 'birth' => (string) ($child['birth'] ?? ''), 'id' => (string) ($child['id'] ?? '')],
            (array) $this->personal('children', []),
        ));
    }
}
