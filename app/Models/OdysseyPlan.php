<?php

namespace App\Models;

use Database\Factories\OdysseyPlanFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One of a member's three Odyssey plans from "Designing Your Life": a five-year life design in one
 * of three variants – the obvious path (current), the alternative, or the wildcard. Each holds a
 * title, a short description, a five-year timeline, up to three open questions and the four gauges
 * (resources, liking, confidence, coherence). Only the member sees their own plans.
 *
 * @property int $id
 * @property int $user_id
 * @property int $household_id
 * @property string $variant
 * @property ?string $title
 * @property ?string $summary
 * @property ?array<int, string> $years
 * @property ?array<int, string> $questions
 * @property ?array<string, int> $gauges
 */
#[Fillable(['user_id', 'household_id', 'variant', 'title', 'summary', 'years', 'questions', 'gauges'])]
class OdysseyPlan extends Model
{
    /** @use HasFactory<OdysseyPlanFactory> */
    use HasFactory;

    public const VARIANTS = ['current', 'alternative', 'wildcard'];

    public const GAUGES = ['resources', 'liking', 'confidence', 'coherence'];

    public const YEARS = 5;

    public const QUESTIONS = 3;

    public const GAUGE_MAX = 5;

    protected function casts(): array
    {
        return [
            'summary' => 'encrypted',
            'years' => 'encrypted:array',
            'questions' => 'encrypted:array',
            'gauges' => 'encrypted:array',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Label, icon and guiding prompt for each of the three plan variants.
     *
     * @return array<string, array{label: string, icon: string, prompt: string}>
     */
    public static function variants(): array
    {
        return [
            'current' => [
                'label' => __('Plan A – The obvious path'),
                'icon' => '🌱',
                'prompt' => __('Your current life, carried forward: what you are already doing, taken to its natural next steps.'),
            ],
            'alternative' => [
                'label' => __('Plan B – If that were gone'),
                'icon' => '🔀',
                'prompt' => __('What you would do if your current path suddenly no longer existed – your next best idea.'),
            ],
            'wildcard' => [
                'label' => __('Plan C – The wildcard'),
                'icon' => '✨',
                'prompt' => __('What you would do if money and other people’s opinions did not matter at all.'),
            ],
        ];
    }

    /**
     * Label and hint for each of the four gauges.
     *
     * @return array<string, array{label: string, hint: string}>
     */
    public static function gauges(): array
    {
        return [
            'resources' => ['label' => __('Resources'), 'hint' => __('Time, money, skills and contacts to pull it off')],
            'liking' => ['label' => __('Liking'), 'hint' => __('How much you like the idea')],
            'confidence' => ['label' => __('Confidence'), 'hint' => __('How confident you are that you could do it')],
            'coherence' => ['label' => __('Coherence'), 'hint' => __('How well it fits who you are and what you believe')],
        ];
    }

    /**
     * A single gauge value, clamped to the allowed range.
     */
    public function gauge(string $key): int
    {
        $value = $this->gauges[$key] ?? 0;

        return is_numeric($value) ? max(0, min(self::GAUGE_MAX, (int) $value)) : 0;
    }

    /**
     * The timeline line for a year (1-based), or an empty string.
     */
    public function year(int $number): string
    {
        $value = $this->years[$number - 1] ?? '';

        return is_string($value) ? trim($value) : '';
    }

    /**
     * Whether the member has put anything into this plan yet.
     */
    public function isStarted(): bool
    {
        return trim((string) $this->title) !== ''
            || trim((string) $this->summary) !== ''
            || collect($this->years ?? [])->filter(fn ($line) => trim((string) $line) !== '')->isNotEmpty()
            || collect($this->questions ?? [])->filter(fn ($line) => trim((string) $line) !== '')->isNotEmpty()
            || collect($this->gauges ?? [])->filter(fn ($value) => (int) $value > 0)->isNotEmpty();
    }
}
