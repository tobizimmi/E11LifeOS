<?php

namespace App\Models;

use Database\Factories\HabitBreakFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Once;

/**
 * Days on which a member's habits pause, e.g. when ill or on holiday: nothing counts as missed,
 * no reminder comes, no streak ends.
 *
 * @property int $id
 * @property int $user_id
 * @property Carbon $starts_on
 * @property Carbon $ends_on
 * @property string $reason
 */
#[Fillable(['user_id', 'starts_on', 'ends_on', 'reason'])]
class HabitBreak extends Model
{
    /** @use HasFactory<HabitBreakFactory> */
    use HasFactory;

    public const MAX_DAYS = 90;

    protected function casts(): array
    {
        return ['starts_on' => 'date', 'ends_on' => 'date'];
    }

    protected static function booted(): void
    {
        // forUser() is kept for the request; a new or removed break counts at once.
        static::saved(fn () => Once::flush());
        static::deleted(fn () => Once::flush());
    }

    /**
     * @return array<string, array{icon: string, label: string}>
     */
    public static function reasons(): array
    {
        return [
            'ill' => ['icon' => '🤒', 'label' => __('Ill')],
            'holiday' => ['icon' => '🏖️', 'label' => __('On holiday')],
            'other' => ['icon' => '☕', 'label' => __('Time out')],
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
     * The member's breaks of the history window, read once per request (asked for every day and habit).
     *
     * @return Collection<int, self>
     */
    public static function forUser(int $userId): Collection
    {
        return once(fn () => self::where('user_id', $userId)->whereDate('ends_on', '>=', today()->subDays(400)->toDateString())->orderBy('starts_on')->get());
    }

    public static function covering(int $userId, Carbon $day): ?self
    {
        $date = $day->toDateString();

        return self::forUser($userId)->first(fn (self $break): bool => $break->starts_on->toDateString() <= $date && $break->ends_on->toDateString() >= $date);
    }

    /**
     * @return array<string, list<string>>
     */
    public static function rules(string $prefix = ''): array
    {
        $last = today()->addDays(self::MAX_DAYS)->toDateString();

        return [
            $prefix.'starts_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:'.today()->subDays(self::MAX_DAYS)->toDateString(), 'before_or_equal:'.$last],
            $prefix.'ends_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:'.$prefix.'starts_on', 'before_or_equal:'.$last],
            $prefix.'reason' => ['required', 'in:'.implode(',', array_keys(self::reasons()))],
        ];
    }

    /**
     * Ends the break: the days already spent stay free, from today on the habits count again.
     */
    public function finish(): void
    {
        $this->starts_on->lt(today()) && $this->ends_on->gte(today())
            ? $this->update(['ends_on' => today()->subDay()->toDateString()])
            : $this->delete();
    }

    public function label(): string
    {
        $reason = self::reasons()[$this->reason] ?? self::reasons()['other'];

        return $reason['icon'].' '.$reason['label'];
    }
}
