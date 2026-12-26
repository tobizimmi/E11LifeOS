<?php

namespace App\Support\RealEstate;

use App\Models\RealEstate;
use App\Models\RealEstateMeter;
use App\Models\RealEstateMeterReading;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Meters of a let property: readings and what was used in a period, also when a meter was exchanged
 * or a tenant moved out in between.
 */
class Metering
{
    /** A reading counts for a day up to this many days away. */
    public const NEAR_DAYS = 31;

    /**
     * @return array<string, list<mixed>>
     */
    public static function rules(int $realEstateId, string $prefix = ''): array
    {
        return [
            $prefix.'name' => ['required', 'string', 'max:100'],
            $prefix.'kind' => ['required', Rule::in(RealEstateMeter::KINDS)],
            $prefix.'unit_id' => ['nullable', Rule::exists('real_estate_units', 'id')->where('real_estate_id', $realEstateId)],
            $prefix.'number' => ['nullable', 'string', 'max:100'],
        ];
    }

    /**
     * Saves a reading; a second one on the same day replaces the first. The value has to fit between
     * its neighbours, otherwise it is a typo or a new meter.
     */
    public static function read(RealEstateMeter $meter, string $day, float $value, string $field = 'value'): void
    {
        $date = Carbon::parse($day)->toDateString();
        $readings = $meter->readings()->get();
        $before = $readings->filter(fn (RealEstateMeterReading $row) => $row->read_on->toDateString() < $date)->last();
        $after = $readings->first(fn (RealEstateMeterReading $row) => $row->read_on->toDateString() > $date);

        if ($before && $value < $before->value) {
            throw ValidationException::withMessages([$field => __('On :date the meter already showed :value. After an exchange, add the new meter as a meter of its own.', ['date' => $before->read_on->format('d.m.Y'), 'value' => self::number($before->value)])]);
        }

        if ($after && $value > $after->value) {
            throw ValidationException::withMessages([$field => __('On :date the meter only showed :value.', ['date' => $after->read_on->format('d.m.Y'), 'value' => self::number($after->value)])]);
        }

        $same = $readings->first(fn (RealEstateMeterReading $row) => $row->read_on->toDateString() === $date);
        $same ? $same->update(['value' => $value]) : $meter->readings()->create(['read_on' => $date, 'value' => $value]);
        $meter->unsetRelation('readings');
    }

    public static function number(float $value): string
    {
        return str_contains($text = number_format($value, 3, ',', '.'), ',') ? rtrim(rtrim($text, '0'), ',') : $text;
    }

    /**
     * What the meters of one flat (or the house) counted in a period. Null when the readings do not
     * cover it; "estimated" when a border lies between two readings that are far away.
     *
     * @param  Collection<int, RealEstateMeter>  $meters
     * @return array{value: float, estimated: bool}|null
     */
    public static function used(Collection $meters, Carbon $start, Carbon $end): ?array
    {
        $value = 0.0;
        $days = collect();
        $firsts = collect();
        $lasts = collect();
        $spans = [];
        $close = fn (Collection $dates, Carbon $day): bool => $dates->contains(fn (Carbon $date) => abs($date->diffInDays($day)) <= self::NEAR_DAYS);

        foreach ($meters as $meter) {
            $readings = $meter->readings->sortBy('read_on')->values();

            if ($readings->count() < 2) {
                // Read once and never again: its share is unknown. A meter that has just been added does not matter yet.
                if ($readings->isNotEmpty() && $readings[0]->read_on->lt($end->copy()->subDays(self::NEAR_DAYS))) {
                    return null;
                }

                continue;
            }

            $from = $start->copy()->max($readings->first()->read_on);
            $to = $end->copy()->min($readings->last()->read_on);

            if ($from->lt($to)) {
                $value += self::at($readings, $to) - self::at($readings, $from);
                $spans[] = [$from, $to];
                $firsts->push($readings->first()->read_on);
                $lasts->push($readings->last()->read_on);
                $days->push(...$readings->map(fn (RealEstateMeterReading $row) => $row->read_on)->all());
            }
        }

        if ($spans === []) {
            return null;
        }

        // A meter that stops or starts in between needs a successor or predecessor (exchange), otherwise a reading is missing.
        foreach ($spans as [$from, $to]) {
            if ((abs($start->diffInDays($from)) > self::NEAR_DAYS && ! $close($lasts, $from)) || (abs($to->diffInDays($end)) > self::NEAR_DAYS && ! $close($firsts, $to))) {
                return null;
            }
        }

        return ['value' => round($value, 3), 'estimated' => ! $close($days, $start) || ! $close($days, $end)];
    }

    /**
     * The value on a day between two readings, as if the use had been even.
     *
     * @param  Collection<int, RealEstateMeterReading>  $readings
     */
    private static function at(Collection $readings, Carbon $day): float
    {
        $before = $readings->filter(fn (RealEstateMeterReading $row) => $row->read_on->lte($day))->last() ?? $readings->first();
        $after = $readings->first(fn (RealEstateMeterReading $row) => $row->read_on->gt($day));

        if (! $after || $after->is($before)) {
            return $before->value;
        }

        return $before->value + ($after->value - $before->value) * $before->read_on->diffInDays($day) / $before->read_on->diffInDays($after->read_on);
    }

    /**
     * The meters with their last reading and the use since the one a year ago.
     *
     * @return list<array{meter: RealEstateMeter, last: ?RealEstateMeterReading, since: ?RealEstateMeterReading, used: ?float}>
     */
    public static function overview(RealEstate $realEstate): array
    {
        return array_values($realEstate->meters()->with(['readings', 'unit'])->get()
            ->sortBy(fn (RealEstateMeter $meter) => [$meter->unit->position ?? -1, $meter->unit->name ?? '', array_search($meter->kind, RealEstateMeter::KINDS, true), $meter->name])
            ->map(function (RealEstateMeter $meter): array {
                $last = $meter->readings->last();
                $since = $last ? $meter->readings->filter(fn (RealEstateMeterReading $row) => $row->read_on->lte($last->read_on->copy()->subMonths(11)))->last() ?? $meter->readings->first() : null;
                $since = $since && $since->isNot($last) ? $since : null;

                return ['meter' => $meter, 'last' => $last, 'since' => $since, 'used' => $last && $since ? round($last->value - $since->value, 3) : null];
            })->all());
    }
}
