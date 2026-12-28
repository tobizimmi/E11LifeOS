<?php

namespace App\Models;

use App\Support\Life\Journal;
use App\Support\Life\SuccessJournal;
use Database\Factories\JournalEntryFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * The journal of a member for one day: mood (1–5), activities, the questions of the morning
 * (grateful for, what would make the day great) and the evening (highlights, what to do better),
 * notes and photos, and the success journal (SuccessJournal). The texts are encrypted.
 *
 * @property int $id
 * @property int $user_id
 * @property Carbon $date
 * @property ?int $mood
 * @property ?array<int, string> $activities
 * @property ?string $grateful
 * @property ?string $great_day
 * @property ?string $highlights
 * @property ?string $better
 * @property ?string $notes
 * @property ?string $reflection
 * @property ?array<int, string> $photos
 * @property ?list<string> $successes
 * @property ?string $learned
 * @property bool $success_done
 */
#[Fillable(['user_id', 'date', 'mood', 'activities', 'grateful', 'great_day', 'highlights', 'better', 'notes', 'reflection', 'photos', 'successes', 'learned'])]
class JournalEntry extends Model
{
    /** @use HasFactory<JournalEntryFactory> */
    use HasFactory;

    protected static function booted(): void
    {
        static::saving(function (JournalEntry $entry): void {
            $entry->success_done = SuccessJournal::isComplete($entry);
        });
        static::deleted(fn (JournalEntry $entry) => collect($entry->photos ?? [])->each(fn (string $path) => Journal::deletePhoto($path)));
    }

    protected function casts(): array
    {
        return [
            'date' => 'date',
            'mood' => 'integer',
            'activities' => 'array',
            'photos' => 'array',
            'grateful' => 'encrypted',
            'great_day' => 'encrypted',
            'highlights' => 'encrypted',
            'better' => 'encrypted',
            'notes' => 'encrypted',
            'reflection' => 'encrypted',
            'successes' => 'encrypted:array',
            'learned' => 'encrypted',
            'success_done' => 'boolean',
        ];
    }

    /**
     * Whether anything was written or chosen.
     */
    public function isEmpty(): bool
    {
        if ($this->mood !== null || ($this->activities ?? []) !== [] || ($this->photos ?? []) !== [] || ($this->successes ?? []) !== []) {
            return false;
        }

        foreach ([$this->grateful, $this->great_day, $this->highlights, $this->better, $this->notes, $this->reflection, $this->learned] as $text) {
            if (trim((string) $text) !== '') {
                return false;
            }
        }

        return true;
    }
}
