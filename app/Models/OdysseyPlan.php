<?php

namespace App\Models;

use Database\Factories\OdysseyPlanFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One of a member's three Odyssey plans from "Designing Your Life": a five-year life design in one
 * of three variants – the obvious path (current), the alternative, or the wildcard. Each holds a
 * title, a short description, a five-year timeline, up to three open questions and the four gauges
 * (resources, liking, confidence, coherence). Only the member sees their own plans.
 *
 * @property int $id
 * @property int $user_id
 * @property ?int $household_id
 * @property string $variant
 * @property ?string $title
 * @property ?string $summary
 * @property ?array<int, string> $years
 * @property ?array<int, string> $year_dates
 * @property ?array<int, string> $questions
 * @property ?string $next_step
 * @property ?string $weather
 * @property ?array<string, int> $gauges
 * @property ?Carbon $updated_at
 */
#[Fillable(['user_id', 'household_id', 'variant', 'title', 'summary', 'years', 'year_dates', 'questions', 'next_step', 'weather', 'gauges'])]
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
            'year_dates' => 'encrypted:array',
            'questions' => 'encrypted:array',
            'next_step' => 'encrypted',
            'weather' => 'encrypted',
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
        return max(0, min(self::GAUGE_MAX, (int) ($this->gauges[$key] ?? 0)));
    }

    /**
     * The timeline line for a year (1-based), or an empty string.
     */
    public function year(int $number): string
    {
        return trim((string) ($this->years[$number - 1] ?? ''));
    }

    /**
     * The optional target date (Y-m-d) of a timeline year, or null.
     */
    public function yearDate(int $number): ?string
    {
        $value = trim((string) ($this->year_dates[$number - 1] ?? ''));

        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 ? $value : null;
    }

    /**
     * Average of the four gauges (0–GAUGE_MAX), for the "best plan" hint.
     */
    public function gaugeAverage(): float
    {
        $values = array_map(fn (string $key) => $this->gauge($key), self::GAUGES);

        return $values === [] ? 0.0 : array_sum($values) / count($values);
    }

    /**
     * Whether the member has put anything into this plan yet.
     */
    public function isStarted(): bool
    {
        return trim((string) $this->title) !== ''
            || trim((string) $this->summary) !== ''
            || trim((string) $this->next_step) !== ''
            || collect($this->years ?? [])->filter(fn ($line) => trim((string) $line) !== '')->isNotEmpty()
            || collect($this->questions ?? [])->filter(fn ($line) => trim((string) $line) !== '')->isNotEmpty()
            || collect($this->gauges ?? [])->filter(fn ($value) => (int) $value > 0)->isNotEmpty();
    }

    /**
     * The whole plan as a plain array, for snapshots.
     *
     * @return array<string, mixed>
     */
    public function toSnapshotArray(): array
    {
        return [
            'variant' => $this->variant,
            'title' => $this->title,
            'summary' => $this->summary,
            'years' => $this->years ?? [],
            'year_dates' => $this->year_dates ?? [],
            'questions' => $this->questions ?? [],
            'next_step' => $this->next_step,
            'weather' => $this->weather,
            'gauges' => collect(self::GAUGES)->mapWithKeys(fn (string $key) => [$key => $this->gauge($key)])->all(),
        ];
    }

    /**
     * Timeline milestones of a member that carry a date, as calendar events in a range.
     *
     * @return list<array{date: string, title: string, variant: string}>
     */
    public static function milestones(User $user, Carbon $from, Carbon $until): array
    {
        $fromDate = $from->toDateString();
        $untilDate = $until->toDateString();
        $variants = self::variants();
        $events = [];

        foreach (self::where('user_id', $user->id)->get() as $plan) {
            for ($number = 1; $number <= self::YEARS; $number++) {
                $date = $plan->yearDate($number);

                if ($date === null || $date < $fromDate || $date > $untilDate) {
                    continue;
                }

                $events[] = [
                    'date' => $date,
                    'title' => $plan->year($number) ?: ($variants[$plan->variant]['label'] ?? $plan->variant),
                    'variant' => $plan->variant,
                ];
            }
        }

        return $events;
    }

    /**
     * The variant with the highest average gauge among started plans (the "best plan" hint), or null.
     *
     * @param  array<string, ?OdysseyPlan>  $plans
     */
    public static function bestVariant(array $plans): ?string
    {
        $best = null;
        $bestScore = 0.0;

        foreach ($plans as $variant => $plan) {
            if ($plan === null || ! $plan->isStarted()) {
                continue;
            }

            $score = $plan->gaugeAverage();

            if ($score > $bestScore) {
                $bestScore = $score;
                $best = $variant;
            }
        }

        return $best;
    }
}
